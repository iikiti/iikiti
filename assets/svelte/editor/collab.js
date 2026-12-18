import { writable, derived, get } from 'svelte/store';
import * as Y from 'yjs';
import * as syncProtocol from 'y-protocols/sync';
import * as awarenessProtocol from 'y-protocols/awareness';
import * as encoding from 'lib0/encoding';
import * as decoding from 'lib0/decoding';
import { authHeader, currentEpoch, contentReplacedNotice } from './state.js';
import { markReady } from '../../js/iikiti/ready.js';
import {
	ORIGIN_LOCAL,
	ORIGIN_META,
	ORIGIN_RECONCILE,
	ORIGIN_UNDO,
	bootstrapYDoc,
	getBlocksMap,
	getMetaMap,
	getRegionsMap,
	yReconcileDuplicates,
	yjsToTree,
} from './yjsTree.js';

const MSG_SYNC = 0;
const MSG_AWARENESS = 1;

/** Stable per-tab identifier so exclusive locks distinguish two tabs of the same user. */
const TAB_ID = typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
	? crypto.randomUUID()
	: `tab_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;

export function getTabId() {
	return TAB_ID;
}

/** @type {import('svelte/store').Writable<Array<{ userId: number|string, displayName: string, color?: string, blockId?: string|null, regionId?: string|null }>>} */
export const collabPeers = writable([]);

/** @type {import('svelte/store').Writable<'disconnected'|'polling'|'connecting'|'connected'>} */
export const collabStatus = writable('disconnected');

/** @type {import('svelte/store').Writable<boolean>} */
export const collabSynced = writable(false);

/** @type {import('svelte/store').Writable<{ effectiveMode: 'collaborative'|'exclusive', source: string, targetSetting: string, siteSetting: string, applicationSetting: string }>} */
export const editingMode = writable({
	effectiveMode: 'collaborative',
	source: 'default',
	targetSetting: 'inherit',
	siteSetting: 'inherit',
	applicationSetting: 'collaborative',
});

/** @type {import('svelte/store').Writable<{ status: 'none'|'acquired'|'locked_by_other'|'locked_by_self_other_tab'|'lost', holder: { userId?: number|string, displayName?: string, acquiredAt?: string, expiresAt?: string }|null, canTakeover: boolean, lockToken: string|null }>} */
export const lockState = writable({
	status: 'none',
	holder: null,
	canTakeover: false,
	lockToken: null,
});

export const isEditorReadOnly = derived(
	[editingMode, lockState],
	([$mode, $lock]) => $mode.effectiveMode === 'exclusive' && $lock.status !== 'acquired',
);

export const yCanUndo = writable(false);
export const yCanRedo = writable(false);

/** @type {Y.Doc | null} */
let activeDoc = null;
/** @type {awarenessProtocol.Awareness | null} */
let activeAwareness = null;
/** @type {Y.UndoManager | null} */
let activeUndoManager = null;
/** @type {WebSocket | null} */
let activeSocket = null;
/** @type {ReturnType<typeof setInterval> | null} */
let pollTimer = null;
/** @type {Record<string, unknown> | null} */
let activeConfig = null;
/** @type {Record<string, any>} */
let activeHooks = {};

/** @type {Map<string, Set<(payload: any) => void>>} */
const signalListeners = new Map();
/** @type {Set<string>} */
const seenSignalNonces = new Set();
let collabConnectedAt = Date.now();

/**
 * Broadcast a lightweight ephemeral signal to co-editors via Yjs `meta.signals`.
 * Written under `ORIGIN_META` so `Y.UndoManager` never records signals.
 *
 * @param {string} channel
 * @param {Record<string, unknown>} [payload]
 * @returns {boolean}
 */
export function broadcastCollabSignal(channel, payload = {}) {
	if (!activeDoc || typeof channel !== 'string' || !channel) return false;
	const nonce = typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
		? crypto.randomUUID()
		: `${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
	seenSignalNonces.add(nonce);
	if (seenSignalNonces.size > 200) {
		const first = seenSignalNonces.values().next().value;
		if (first) seenSignalNonces.delete(first);
	}
	const metaMap = getMetaMap(activeDoc);
	activeDoc.transact(() => {
		metaMap.set('signals', { channel, payload, nonce, ts: Date.now() });
	}, ORIGIN_META);
	return true;
}

/**
 * Subscribe to lightweight co-editor signals on the given channel.
 *
 * @param {string} channel
 * @param {(payload: any) => void} callback
 * @returns {() => void}
 */
export function onCollabSignal(channel, callback) {
	if (typeof channel !== 'string' || !channel || typeof callback !== 'function') {
		return () => {};
	}
	let set = signalListeners.get(channel);
	if (!set) {
		set = new Set();
		signalListeners.set(channel, set);
	}
	set.add(callback);
	return () => {
		set?.delete(callback);
		if (set && set.size === 0) signalListeners.delete(channel);
	};
}

/**
 * Expose the lightweight collab signal API on `window.iikiti.editor.collab`.
 */
export function installCollabApi() {
	if (typeof window === 'undefined') return;
	const w = /** @type {any} */ (window);
	w.iikiti = w.iikiti ?? {};
	w.iikiti.editor = w.iikiti.editor ?? {};
	w.iikiti.editor.collab = {
		broadcastSignal: broadcastCollabSignal,
		onSignal: onCollabSignal,
		status: collabStatus,
	};
	markReady('editor.collab');
}

export function getYDoc() {
	return activeDoc;
}

export function getAwareness() {
	return activeAwareness;
}

export function getUndoManager() {
	return activeUndoManager;
}

/**
 * Returns a Y.XmlFragment for the given block ID when WebSocket collaboration is active.
 *
 * @param {string} blockId
 * @returns {Y.XmlFragment | null}
 */
export function getYXmlFragment(blockId) {
	if (!activeDoc || !blockId) return null;
	return activeDoc.getXmlFragment(`block:${blockId}`);
}

/**
 * Returns HTTP headers carrying the active exclusive lock fencing token + tabId.
 *
 * @returns {Record<string, string>}
 */
export function getLockHeaders() {
	const currentLock = get(lockState);
	if (!currentLock.lockToken) {
		return { 'X-Editor-Tab-Id': TAB_ID };
	}
	return {
		'X-Editor-Lock-Token': currentLock.lockToken,
		'X-Editor-Tab-Id': TAB_ID,
	};
}

/**
 * Marks the current lock as lost (e.g., on HTTP 423 Locked from a write endpoint).
 *
 * @param {Record<string, unknown> | null} [holder]
 */
export function markLockLost(holder = null) {
	lockState.update((prev) => ({
		...prev,
		status: 'lost',
		holder: holder ?? prev.holder,
		lockToken: null,
	}));
}

/**
 * Broadcasts the local user's selected block & active region over Yjs awareness.
 *
 * @param {string | null} blockId
 * @param {string | null} [regionId]
 */
export function setSelectedBlockAwareness(blockId, regionId = null) {
	if (!activeAwareness) return;
	activeAwareness.setLocalStateField('selection', {
		blockId: typeof blockId === 'string' && blockId ? blockId : null,
		regionId: typeof regionId === 'string' && regionId ? regionId : null,
	});
}

/**
 * Broadcasts a server-confirmed draft version & saved tree hash to all connected peers.
 *
 * @param {number} version
 * @param {string} treeHash
 * @param {string} [savedBy]
 */
export function broadcastSavedVersion(version, treeHash, savedBy = '') {
	if (!activeDoc) return;
	const meta = getMetaMap(activeDoc);
	activeDoc.transact(() => {
		const prev = Number(meta.get('draftVersion') ?? 0);
		if (version >= prev) {
			meta.set('draftVersion', version);
			meta.set('lastSavedHash', treeHash);
			meta.set('lastSavedAt', Date.now());
			if (savedBy) meta.set('lastSavedBy', savedBy);
		}
	}, ORIGIN_META);
}

/**
 * Broadcasts a server-confirmed settings version to all connected peers.
 *
 * @param {number} version
 */
export function broadcastSettingsVersion(version) {
	if (!activeDoc) return;
	const meta = getMetaMap(activeDoc);
	activeDoc.transact(() => {
		const prev = Number(meta.get('settingsVersion') ?? 0);
		if (version >= prev) {
			meta.set('settingsVersion', version);
		}
	}, ORIGIN_META);
}

let sessionSeq = 0;
/** @type {AbortController|null} */
let activeAbort = null;
/** @type {ReturnType<typeof setTimeout> | null} */
let reconnectTimer = null;
let reconnectAttempts = 0;
const MAX_RECONNECT_ATTEMPTS = 5;

function safeHexColor(raw) {
	return typeof raw === 'string' && /^#[0-9a-f]{6}$/i.test(raw) ? raw : '#2563eb';
}

function applyRoomResponseModeAndLock(data) {
	if (!data || typeof data !== 'object') return;
	if (data.editingMode && typeof data.editingMode === 'object') {
		editingMode.set({
			effectiveMode: data.editingMode.effectiveMode === 'exclusive' ? 'exclusive' : 'collaborative',
			source: String(data.editingMode.source ?? 'default'),
			targetSetting: String(data.editingMode.targetSetting ?? 'inherit'),
			siteSetting: String(data.editingMode.siteSetting ?? 'inherit'),
			applicationSetting: String(data.editingMode.applicationSetting ?? 'collaborative'),
		});
	}

	const nextMode = data.editingMode?.effectiveMode === 'exclusive' ? 'exclusive' : get(editingMode).effectiveMode;
	if (nextMode === 'exclusive') {
		const prev = get(lockState);
		const incomingStatus = String(data.lockStatus ?? 'none');
		if (incomingStatus === 'acquired') {
			lockState.set({
				status: 'acquired',
				holder: data.lockHolder ?? null,
				canTakeover: false,
				lockToken: typeof data.lockToken === 'string' ? data.lockToken : null,
			});
		} else {
			// If we previously held the lock and heartbeat now says someone else holds it, mark 'lost'
			const status = prev.status === 'acquired'
				? 'lost'
				: (incomingStatus === 'locked_by_self_other_tab' ? 'locked_by_self_other_tab' : 'locked_by_other');
			lockState.set({
				status,
				holder: data.lockHolder ?? null,
				canTakeover: Boolean(data.canTakeover),
				lockToken: null,
			});
		}
	} else {
		lockState.set({
			status: 'none',
			holder: null,
			canTakeover: false,
			lockToken: null,
		});
	}
}

/**
 * Connects to the collaboration room via `POST /api/editor/room/{contextType}/{contextId}`.
 *
 * @param {Record<string, unknown>} config
 * @param {Record<string, any>} [hooks]
 */
export async function connectCollab(config, hooks = {}) {
	disconnectCollab();

	const mySession = ++sessionSeq;
	activeAbort = new AbortController();
	activeConfig = config;
	activeHooks = hooks;

	if (config['editingMode'] && typeof config['editingMode'] === 'object') {
		applyRoomResponseModeAndLock({ editingMode: config['editingMode'], lockStatus: 'none' });
	}

	const contextType = typeof config['contextType'] === 'string' ? config['contextType'] : '';
	const contextId = config['contextId'];
	if (!contextType || contextId === undefined || contextId === null) return;

	const apiBase = typeof config['apiBase'] === 'string' && config['apiBase'] ? config['apiBase'] : '/api';
	const token = typeof config['apiToken'] === 'string' ? config['apiToken'] : '';
	const roomUrl = `${apiBase}/editor/room/${encodeURIComponent(contextType)}/${encodeURIComponent(String(contextId))}`;

	const enterRoom = async () => {
		const res = await fetch(roomUrl, {
			method: 'POST',
			credentials: 'same-origin',
			signal: activeAbort?.signal,
			headers: { 'Content-Type': 'application/json', ...authHeader(token) },
			body: JSON.stringify({
				epoch: get(currentEpoch),
				blockId: hooks.getSelectedBlockId?.() ?? null,
				locale: hooks.getLocale?.() ?? null,
				tabId: TAB_ID,
			}),
		});
		const data = await res.json().catch(() => null);
		if (res.status === 409 || (data?.contentReplaced && Number(data.epoch ?? 0) !== get(currentEpoch))) {
			const by = data?.contentReplaced?.authorLabel ? ` by ${data.contentReplaced.authorLabel}` : '';
			contentReplacedNotice.set({
				reason: 'epoch',
				message: `Content was restored or replaced${by}. Reload the latest draft before continuing.`,
			});
			return null;
		}
		if (res.ok && data) {
			applyRoomResponseModeAndLock(data);
			if (Array.isArray(data.presence)) {
				collabPeers.set(data.presence);
			}
		}
		return data;
	};

	const initial = await enterRoom().catch(() => null);
	if (mySession !== sessionSeq) return;

	const scheduleReconnect = () => {
		if (mySession !== sessionSeq || reconnectAttempts >= MAX_RECONNECT_ATTEMPTS) return;
		if (get(editingMode).effectiveMode === 'exclusive') return;
		const delay = Math.min(16_000, 1000 * 2 ** reconnectAttempts);
		reconnectAttempts += 1;
		reconnectTimer = setTimeout(async () => {
			reconnectTimer = null;
			if (mySession !== sessionSeq) return;
			const next = await enterRoom().catch(() => null);
			if (mySession !== sessionSeq) return;
			if (next?.wsUrl && next?.ticket && get(editingMode).effectiveMode === 'collaborative') {
				openSocket(next.wsUrl, next.ticket, config, mySession, scheduleReconnect);
			} else {
				scheduleReconnect();
			}
		}, delay);
	};

	if (initial?.wsUrl && initial?.ticket && get(editingMode).effectiveMode === 'collaborative') {
		reconnectAttempts = 0;
		openSocket(initial.wsUrl, initial.ticket, config, mySession, scheduleReconnect);
	} else {
		collabStatus.set('polling');
	}

	pollTimer = setInterval(() => {
		if (mySession !== sessionSeq) return;
		void fetch(`${roomUrl}/heartbeat`, {
			method: 'POST',
			credentials: 'same-origin',
			signal: activeAbort?.signal,
			headers: { 'Content-Type': 'application/json', ...authHeader(token) },
			body: JSON.stringify({
				epoch: get(currentEpoch),
				blockId: hooks.getSelectedBlockId?.() ?? null,
				locale: hooks.getLocale?.() ?? null,
				tabId: TAB_ID,
			}),
		})
			.then(async (res) => {
				if (mySession !== sessionSeq) return;
				const data = await res.json().catch(() => null);
				if (res.status === 409 || (data?.contentReplaced && Number(data.epoch ?? 0) !== get(currentEpoch))) {
					const by = data?.contentReplaced?.authorLabel ? ` by ${data.contentReplaced.authorLabel}` : '';
					contentReplacedNotice.set({
						reason: 'epoch',
						message: `Content was restored or replaced${by}. Reload the latest draft before continuing.`,
					});
					if (activeSocket) {
						activeSocket.close(4009, 'stale_epoch');
						activeSocket = null;
					}
					return;
				}
				if (res.ok && data) {
					applyRoomResponseModeAndLock(data);
					if (get(editingMode).effectiveMode === 'exclusive' && activeSocket) {
						activeSocket.close(1000, 'mode_changed');
						activeSocket = null;
					}
					if (Array.isArray(data.presence) && (!activeSocket || activeSocket.readyState !== WebSocket.OPEN)) {
						collabPeers.set(data.presence);
					}
				}
			})
			.catch(() => {
				/* ignore transient network errors */
			});
	}, 15_000);
}

/**
 * Attempts to take over an active exclusive lock.
 *
 * @param {Record<string, unknown>} [configOverride]
 * @returns {Promise<{ ok: boolean, error?: string, version?: number, epoch?: number }>}
 */
export async function takeoverEditorLock(configOverride) {
	const cfg = configOverride ?? activeConfig;
	if (!cfg) return { ok: false, error: 'Editor configuration unavailable.' };
	const contextType = typeof cfg['contextType'] === 'string' ? cfg['contextType'] : '';
	const contextId = cfg['contextId'];
	if (!contextType || contextId === undefined || contextId === null) {
		return { ok: false, error: 'Invalid editor context.' };
	}
	const apiBase = typeof cfg['apiBase'] === 'string' && cfg['apiBase'] ? cfg['apiBase'] : '/api';
	const token = typeof cfg['apiToken'] === 'string' ? cfg['apiToken'] : '';
	const url = `${apiBase}/editor/room/${encodeURIComponent(contextType)}/${encodeURIComponent(String(contextId))}/takeover`;

	try {
		const res = await fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', ...authHeader(token) },
			body: JSON.stringify({
				tabId: TAB_ID,
				locale: activeHooks.getLocale?.() ?? null,
			}),
		});
		const data = await res.json().catch(() => ({ ok: false }));
		if (!res.ok || !data.ok) {
			return { ok: false, error: data.error ? String(data.error) : 'Could not take over lock.' };
		}
		lockState.set({
			status: 'acquired',
			holder: data.lockHolder ?? null,
			canTakeover: false,
			lockToken: typeof data.lockToken === 'string' ? data.lockToken : null,
		});
		return {
			ok: true,
			version: Number(data.version ?? 0),
			epoch: Number(data.epoch ?? 0),
		};
	} catch {
		return { ok: false, error: 'Network error while taking over lock.' };
	}
}

/**
 * Re-attempts room admission (used by the lock banner's in-place Retry button).
 */
export async function retryRoomConnection() {
	if (!activeConfig) return;
	await connectCollab(activeConfig, activeHooks);
}

/**
 * Best-effort release of exclusive lock + presence on tab close / editor unmount.
 *
 * @param {Record<string, unknown>} [configOverride]
 */
export function leaveCollabRoom(configOverride) {
	const cfg = configOverride ?? activeConfig;
	if (!cfg) return;
	const contextType = typeof cfg['contextType'] === 'string' ? cfg['contextType'] : '';
	const contextId = cfg['contextId'];
	if (!contextType || contextId === undefined || contextId === null) return;
	const apiBase = typeof cfg['apiBase'] === 'string' && cfg['apiBase'] ? cfg['apiBase'] : '/api';
	const token = typeof cfg['apiToken'] === 'string' ? cfg['apiToken'] : '';
	const url = `${apiBase}/editor/room/${encodeURIComponent(contextType)}/${encodeURIComponent(String(contextId))}/leave`;

	try {
		void fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			keepalive: true,
			headers: { 'Content-Type': 'application/json', ...authHeader(token) },
			body: JSON.stringify({
				tabId: TAB_ID,
				locale: activeHooks.getLocale?.() ?? null,
			}),
		});
	} catch {
		/* ignore */
	}
}

/**
 * @param {Y.Doc} ydoc
 * @param {awarenessProtocol.Awareness} awareness
 */
function attachYDocObservers(ydoc, awareness) {
	const blocksMap = getBlocksMap(ydoc);
	const regionsMap = getRegionsMap(ydoc);
	const metaMap = getMetaMap(ydoc);

	const undoManager = new Y.UndoManager([blocksMap, regionsMap], {
		trackedOrigins: new Set([ORIGIN_LOCAL]),
		captureTimeout: 400,
	});
	activeUndoManager = undoManager;

	const syncUndoFlags = () => {
		yCanUndo.set(undoManager.undoStack.length > 0);
		yCanRedo.set(undoManager.redoStack.length > 0);
	};
	undoManager.on('stack-item-added', syncUndoFlags);
	undoManager.on('stack-item-popped', syncUndoFlags);
	undoManager.on('stack-cleared', syncUndoFlags);
	syncUndoFlags();

	const handleTreeChange = (events, transaction) => {
		if (!activeDoc || activeDoc !== ydoc) return;
		if (transaction.origin === ORIGIN_LOCAL || transaction.origin === ORIGIN_BOOTSTRAP || transaction.origin === ORIGIN_META) {
			return;
		}
		const isLocalUndo = transaction.origin === undoManager || transaction.origin === ORIGIN_UNDO;
		const regionIds = activeHooks.getRegionIds?.() ?? [];
		const nextTree = yjsToTree(ydoc, regionIds);
		activeHooks.onRemoteTree?.(nextTree, isLocalUndo);

		// Deterministic lowest-clientID duplicate compaction only on structural array changes
		const hasStructuralChange = Array.isArray(events) && events.some((ev) => ev?.target instanceof Y.Array);
		if (hasStructuralChange && transaction.origin !== ORIGIN_RECONCILE) {
			const clientIds = Array.from(awareness.getStates().keys());
			clientIds.push(ydoc.clientID);
			if (ydoc.clientID === Math.min(...clientIds)) {
				yReconcileDuplicates(ydoc);
			}
		}
	};

	blocksMap.observeDeep(handleTreeChange);
	regionsMap.observeDeep(handleTreeChange);

	metaMap.observe((event, transaction) => {
		if (!activeDoc || activeDoc !== ydoc) return;
		if (event.keysChanged?.has('signals')) {
			const signal = metaMap.get('signals');
			if (signal && typeof signal === 'object' && typeof signal.channel === 'string' && typeof signal.nonce === 'string') {
				const signalTs = Number(signal.ts ?? 0);
				if (signalTs >= collabConnectedAt - 1000 && !seenSignalNonces.has(signal.nonce)) {
					seenSignalNonces.add(signal.nonce);
					if (seenSignalNonces.size > 200) {
						const first = seenSignalNonces.values().next().value;
						if (first) seenSignalNonces.delete(first);
					}
					const listeners = signalListeners.get(signal.channel);
					if (listeners) {
						for (const cb of listeners) {
							try {
								cb(signal.payload ?? {});
							} catch {
								/* plugin signal listeners must not break collab sync */
							}
						}
					}
				}
			}
		}
		if (transaction.origin === ORIGIN_META || transaction.origin === ORIGIN_BOOTSTRAP) return;
		const remoteVersion = Number(metaMap.get('draftVersion') ?? 0);
		const lastSavedHash = typeof metaMap.get('lastSavedHash') === 'string' ? String(metaMap.get('lastSavedHash')) : null;
		if (remoteVersion > 0) {
			activeHooks.onRemoteVersion?.(remoteVersion, lastSavedHash);
		}
		const remoteSettingsVersion = Number(metaMap.get('settingsVersion') ?? 0);
		if (remoteSettingsVersion > 0) {
			activeHooks.onRemoteSettingsVersion?.(remoteSettingsVersion);
		}
	});
}

/**
 * @param {string} wsUrl
 * @param {string} ticket
 * @param {Record<string, unknown>} config
 * @param {number} mySession
 * @param {() => void} scheduleReconnect
 */
function openSocket(wsUrl, ticket, config, mySession, scheduleReconnect) {
	collabSynced.set(false);
	collabStatus.set('connecting');
	collabConnectedAt = Date.now();
	activeDoc = new Y.Doc();
	activeAwareness = new awarenessProtocol.Awareness(activeDoc);
	attachYDocObservers(activeDoc, activeAwareness);

	const user = /** @type {Record<string, unknown>} */ (config['user'] ?? {});
	activeAwareness.setLocalStateField('user', {
		name: String(user['username'] ?? user['name'] ?? 'Editor'),
		color: safeHexColor(user['color']),
	});
	activeAwareness.setLocalStateField('selection', {
		blockId: activeHooks.getSelectedBlockId?.() ?? null,
		regionId: activeHooks.getActiveRegionId?.() ?? null,
	});

	const ws = new WebSocket(wsUrl, [`iikiti-ticket.${ticket}`]);
	ws.binaryType = 'arraybuffer';
	activeSocket = ws;

	let bootstrapped = false;

	ws.addEventListener('open', () => {
		if (activeSocket !== ws || !activeDoc || !activeAwareness) return;
		reconnectAttempts = 0;
		collabStatus.set('connected');
		const enc = encoding.createEncoder();
		encoding.writeVarUint(enc, MSG_SYNC);
		syncProtocol.writeSyncStep1(enc, activeDoc);
		ws.send(encoding.toUint8Array(enc));

		const awEnc = encoding.createEncoder();
		encoding.writeVarUint(awEnc, MSG_AWARENESS);
		encoding.writeVarUint8Array(awEnc, awarenessProtocol.encodeAwarenessUpdate(activeAwareness, [activeDoc.clientID]));
		ws.send(encoding.toUint8Array(awEnc));
	});

	ws.addEventListener('message', (event) => {
		if (activeSocket !== ws || !activeDoc || !activeAwareness) return;
		try {
			const dec = decoding.createDecoder(new Uint8Array(/** @type {ArrayBuffer} */ (event.data)));
			const msgType = decoding.readVarUint(dec);
			if (msgType === MSG_SYNC) {
				const enc = encoding.createEncoder();
				encoding.writeVarUint(enc, MSG_SYNC);
				const syncType = syncProtocol.readSyncMessage(dec, enc, activeDoc, ws);
				if (syncType === syncProtocol.messageYjsSyncStep2) {
					if (!bootstrapped) {
						bootstrapped = true;
						const initialTree = activeHooks.getInitialTree?.() ?? {};
						const initialVersion = Number(activeHooks.getVersion?.() ?? 0);
						const settingsVersion = Number(activeHooks.getSettingsVersion?.() ?? 0);
						const { seeded } = bootstrapYDoc(activeDoc, initialTree, initialVersion, settingsVersion);
						if (!seeded) {
							const regionIds = activeHooks.getRegionIds?.() ?? [];
							activeHooks.onRemoteTree?.(yjsToTree(activeDoc, regionIds), false);
							const meta = getMetaMap(activeDoc);
							const remoteVersion = Number(meta.get('draftVersion') ?? 0);
							if (remoteVersion > 0) {
								activeHooks.onRemoteVersion?.(remoteVersion, typeof meta.get('lastSavedHash') === 'string' ? String(meta.get('lastSavedHash')) : null);
							}
							const remoteSettingsVersion = Number(meta.get('settingsVersion') ?? 0);
							if (remoteSettingsVersion > 0) {
								activeHooks.onRemoteSettingsVersion?.(remoteSettingsVersion);
							}
						}
					}
					collabSynced.set(true);
				}
				if (encoding.length(enc) > 1) {
					ws.send(encoding.toUint8Array(enc));
				}
			} else if (msgType === MSG_AWARENESS) {
				awarenessProtocol.applyAwarenessUpdate(activeAwareness, decoding.readVarUint8Array(dec), ws);
				const peers = [];
				for (const [clientId, state] of activeAwareness.getStates().entries()) {
					if (clientId !== activeDoc.clientID && state?.user) {
						peers.push({
							userId: clientId,
							displayName: String(state.user.name ?? 'Collaborator'),
							color: safeHexColor(state.user.color),
							blockId: typeof state.selection?.blockId === 'string' ? state.selection.blockId : null,
							regionId: typeof state.selection?.regionId === 'string' ? state.selection.regionId : null,
						});
					}
				}
				collabPeers.set(peers);
			}
		} catch {
			ws.close(1003, 'Malformed frame');
		}
	});

	activeDoc.on('update', (update, origin) => {
		if (origin === ws || activeSocket !== ws || ws.readyState !== WebSocket.OPEN) return;
		const enc = encoding.createEncoder();
		encoding.writeVarUint(enc, MSG_SYNC);
		syncProtocol.writeUpdate(enc, update);
		ws.send(encoding.toUint8Array(enc));
	});

	activeAwareness.on('update', ({ added, updated, removed }, origin) => {
		if (origin === ws || activeSocket !== ws || ws.readyState !== WebSocket.OPEN) return;
		const changed = added.concat(updated, removed);
		const enc = encoding.createEncoder();
		encoding.writeVarUint(enc, MSG_AWARENESS);
		encoding.writeVarUint8Array(enc, awarenessProtocol.encodeAwarenessUpdate(activeAwareness, changed));
		ws.send(encoding.toUint8Array(enc));
	});

	ws.addEventListener('close', (event) => {
		if (activeSocket === ws) {
			activeSocket = null;
			collabSynced.set(false);
			if (activeUndoManager) {
				activeUndoManager.destroy();
				activeUndoManager = null;
			}
			yCanUndo.set(false);
			yCanRedo.set(false);
			if (activeAwareness) {
				activeAwareness.destroy();
				activeAwareness = null;
			}
			if (activeDoc) {
				activeDoc.destroy();
				activeDoc = null;
			}
			collabStatus.set('polling');
			const fatalCodes = new Set([1000, 1008, 4001, 4003, 4009]);
			if (mySession === sessionSeq && !fatalCodes.has(event?.code)) {
				scheduleReconnect();
			}
		}
	});
}

export function disconnectCollab() {
	++sessionSeq;
	collabSynced.set(false);
	if (reconnectTimer) {
		clearTimeout(reconnectTimer);
		reconnectTimer = null;
	}
	reconnectAttempts = 0;
	if (activeAbort) {
		activeAbort.abort();
		activeAbort = null;
	}
	if (pollTimer) {
		clearInterval(pollTimer);
		pollTimer = null;
	}
	if (activeUndoManager) {
		activeUndoManager.destroy();
		activeUndoManager = null;
	}
	yCanUndo.set(false);
	yCanRedo.set(false);
	if (activeAwareness && activeDoc) {
		try {
			awarenessProtocol.removeAwarenessStates(activeAwareness, [activeDoc.clientID], 'disconnect');
		} catch {
			/* ignore */
		}
	}
	if (activeSocket) {
		activeSocket.close(1000, 'disconnect');
		activeSocket = null;
	}
	if (activeAwareness) {
		activeAwareness.destroy();
		activeAwareness = null;
	}
	if (activeDoc) {
		activeDoc.destroy();
		activeDoc = null;
	}
	collabPeers.set([]);
	collabStatus.set('disconnected');
}
