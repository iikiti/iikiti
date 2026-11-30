import { writable, get } from 'svelte/store';
import * as Y from 'yjs';
import * as syncProtocol from 'y-protocols/sync';
import * as awarenessProtocol from 'y-protocols/awareness';
import * as encoding from 'lib0/encoding';
import * as decoding from 'lib0/decoding';
import { authHeader, currentEpoch, contentReplacedNotice } from './state.js';

const MSG_SYNC = 0;
const MSG_AWARENESS = 1;

/** @type {import('svelte/store').Writable<Array<{ userId: number|string, displayName: string, color?: string, blockId?: string|null }>>} */
export const collabPeers = writable([]);

/** @type {import('svelte/store').Writable<'disconnected'|'polling'|'connecting'|'connected'>} */
export const collabStatus = writable('disconnected');

/** @type {import('svelte/store').Writable<boolean>} */
export const collabSynced = writable(false);

/** @type {Y.Doc | null} */
let activeDoc = null;
/** @type {awarenessProtocol.Awareness | null} */
let activeAwareness = null;
/** @type {WebSocket | null} */
let activeSocket = null;
/** @type {ReturnType<typeof setInterval> | null} */
let pollTimer = null;

export function getYDoc() {
	return activeDoc;
}

export function getAwareness() {
	return activeAwareness;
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

/**
 * Connects to the collaboration room via `POST /api/editor/room/{contextType}/{contextId}`.
 * Uses Yjs over WebSocket when `wsUrl` + `ticket` are returned; otherwise falls back to
 * lightweight POST heartbeat polling for presence and epoch-conflict detection.
 *
 * @param {Record<string, unknown>} config
 * @param {{ getSelectedBlockId?: () => string|null, getLocale?: () => string|null }} [hooks]
 */
export async function connectCollab(config, hooks = {}) {
	disconnectCollab();

	const mySession = ++sessionSeq;
	activeAbort = new AbortController();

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
		if (res.ok && Array.isArray(data?.presence)) {
			collabPeers.set(data.presence);
		}
		return data;
	};

	const initial = await enterRoom().catch(() => null);
	if (mySession !== sessionSeq) return;

	const scheduleReconnect = () => {
		if (mySession !== sessionSeq || reconnectAttempts >= MAX_RECONNECT_ATTEMPTS) return;
		const delay = Math.min(16_000, 1000 * 2 ** reconnectAttempts);
		reconnectAttempts += 1;
		reconnectTimer = setTimeout(async () => {
			reconnectTimer = null;
			if (mySession !== sessionSeq) return;
			const next = await enterRoom().catch(() => null);
			if (mySession !== sessionSeq) return;
			if (next?.wsUrl && next?.ticket) {
				openSocket(next.wsUrl, next.ticket, config, mySession, scheduleReconnect);
			} else {
				scheduleReconnect();
			}
		}, delay);
	};

	if (initial?.wsUrl && initial?.ticket) {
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
				if (res.ok && Array.isArray(data?.presence) && (!activeSocket || activeSocket.readyState !== WebSocket.OPEN)) {
					collabPeers.set(data.presence);
				}
			})
			.catch(() => {
				/* ignore transient network errors */
			});
	}, 15_000);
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
	activeDoc = new Y.Doc();
	activeAwareness = new awarenessProtocol.Awareness(activeDoc);

	const user = /** @type {Record<string, unknown>} */ (config['user'] ?? {});
	activeAwareness.setLocalStateField('user', {
		name: String(user['username'] ?? user['name'] ?? 'Editor'),
		color: safeHexColor(user['color']),
	});

	const ws = new WebSocket(wsUrl, [`iikiti-ticket.${ticket}`]);
	ws.binaryType = 'arraybuffer';
	activeSocket = ws;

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
			if (activeAwareness) {
				activeAwareness.destroy();
				activeAwareness = null;
			}
			if (activeDoc) {
				activeDoc.destroy();
				activeDoc = null;
			}
			collabStatus.set('polling');
			const fatalCodes = new Set([1008, 4001, 4003, 4009]);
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
	if (activeAwareness && activeDoc) {
		try {
			awarenessProtocol.removeAwarenessStates(activeAwareness, [activeDoc.clientID], 'disconnect');
		} catch {
			/* ignore */
		}
	}
	if (activeSocket) {
		activeSocket.close();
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
