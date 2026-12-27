import { derived, get, writable } from 'svelte/store';
import { notifications } from '../../js/iikiti/notifications.js';
import { markReady } from '../../js/iikiti/ready.js';
import { runPrePublishHooks } from './prePublishHooks.js';
import { cloneForPaste, duplicateUserIds, pasteTarget } from './blockClipboard.js';
import { canPlaceBlock } from './layerDrop.js';
import { setSidebarMode } from './extensions.js';
import {
	broadcastSavedVersion,
	broadcastSettingsVersion,
	collabStatus,
	collabSynced,
	editingMode,
	getLockHeaders,
	getUndoManager,
	getYDoc,
	isEditorReadOnly,
	markLockLost,
	setSelectedBlockAwareness,
	yCanRedo,
	yCanUndo,
} from './collab.js';
import {
	hashTree,
	yAddBlock,
	yDeleteBlock,
	yMoveBlock,
	yReplaceNode,
	yReplaceTree,
	yUpdateNode,
} from './yjsTree.js';

/**
 * @typedef {object} BlockNode
 * @property {string} id
 * @property {string} type
 * @property {Record<string, unknown>} [content]
 * @property {Record<string, unknown>} [style]
 * @property {Record<string, unknown>} [element]
 * @property {'default'|'always'|'never'} [renderMode]
 * @property {'none'|'global'|'user_group'} [cacheMode]
 * @property {string} [cacheGroupId]
 * @property {Record<string, string>} [bindings] Per-content-field dynamic
 *                                               bindings (e.g. to a `query`
 *                                               block's result fields)
 * @property {BlockNode[]} [children]
 */

/**
 * @typedef {object} RegionInfo
 * @property {string} id
 * @property {string} role
 * @property {string} name
 * @property {string[]} allowed
 */

/**
 * @typedef {object} EditorState
 * @property {Record<string, unknown>} config
 * @property {Record<string, Record<string, unknown>>} blockTypes
 * @property {RegionInfo[]} regions
 * @property {Record<string, BlockNode[]>} tree
 * @property {string|null} selected
 * @property {boolean} dirty
 * @property {number} version
 * @property {Array<Record<string, BlockNode[]>>} history
 * @property {number} historyPos
 */

const DEFAULT_STATE = {
	config: {},
	blockTypes: {},
	regions: [],
	tree: {},
	selected: null,
	dirty: false,
	settingsValues: {},
	settingsVersion: 0,
	settingsDirty: false,
	settingsHasDraft: false,
	version: 0,
	history: [],
	historyPos: -1,
};

const state = writable({ ...DEFAULT_STATE });

export const tree = derived(state, ($) => $.tree);
export const selected = derived(state, ($) => $.selected);
export const blockTypes = derived(state, ($) => $.blockTypes);
export const regions = derived(state, ($) => $.regions);
export const editorConfig = derived(state, ($) => $.config);
export const canPublish = derived(state, ($) => $.config['canPublish']);
export const publishingConfig = derived(state, ($) => /** @type {Record<string, any> | null} */ ($.config['publishing'] ?? null));
export const publishingStatusOverride = writable(null);
export const publishingStatus = derived([publishingConfig, publishingStatusOverride], ([$cfg, $ovr]) => $ovr ?? $cfg?.status ?? null);
export const previewLinksModalOpen = writable(false);
export const currentEpoch = derived(state, ($) => Number($.config['epoch'] ?? 0));
export const currentVersion = derived(state, ($) => $.version);
export const contentReplacedNotice = writable(null);

export function reloadEditorLatest() {
	if (typeof window !== 'undefined') {
		window.location.reload();
	}
}
export const apiBase = derived(state, ($) => ($.config['apiBase'] || '/api'));
export const apiToken = derived(state, ($) => $.config['apiToken']);
export const apiSiteHost = derived(state, ($) => String($.config['apiSiteHost'] ?? ''));
export const apiSiteScheme = derived(state, ($) => String($.config['apiSiteScheme'] ?? 'https'));
/** Server-generated icon SVG keyed by icon name (see EditorStateController). */
export const iconSvgs = derived(state, ($) => /** @type {Record<string, string>} */ ($.config['iconSvgs'] ?? {}));
/** Server-generated font glyph references keyed by icon reference (see EditorStateController). */
export const iconGlyphs = derived(state, ($) => /** @type {Record<string, string>} */ ($.config['iconGlyphs'] ?? {}));
export const dirty = derived(state, ($) => $.dirty || $.settingsDirty);
export const settingsDirty = derived(state, ($) => $.settingsDirty);
export const editorSettings = derived(state, ($) => ({
	targetType: String($.config['settingsContextType'] ?? 'template'),
	targetId: Number($.config['settingsContextId'] ?? 0),
	label: String($.config['settingsLabel'] ?? 'Template Settings'),
	values: $.settingsValues,
	version: $.settingsVersion,
	hasDraft: $.settingsHasDraft,
	options: Array.isArray($.config['settingsContextOptions']) ? $.config['settingsContextOptions'] : [],
}));
export const canUndo = derived(
	[state, collabStatus, collabSynced, yCanUndo],
	([$s, $status, $synced, $yUndo]) => ($status === 'connected' && $synced ? $yUndo : $s.historyPos > 0),
);
export const canRedo = derived(
	[state, collabStatus, collabSynced, yCanRedo],
	([$s, $status, $synced, $yRedo]) => ($status === 'connected' && $synced ? $yRedo : ($s.history.length > 0 && $s.historyPos < $s.history.length - 1)),
);
/** @type {import('svelte/store').Writable<'idle'|'saving'|'saved'|'error'>} */
export const autosaveStatus = writable('idle');

/** @returns {boolean} */
function isCollabYjsActive() {
	return get(collabStatus) === 'connected' && get(collabSynced) && Boolean(getYDoc());
}

/** @type {ReturnType<typeof setTimeout> | null} */
let autosaveTimer = null;
/** @type {ReturnType<typeof setTimeout> | null} */
let autosaveMaxTimer = null;

export function cancelAutosave() {
	if (autosaveTimer) {
		clearTimeout(autosaveTimer);
		autosaveTimer = null;
	}
	if (autosaveMaxTimer) {
		clearTimeout(autosaveMaxTimer);
		autosaveMaxTimer = null;
	}
}

export function scheduleAutosave() {
	if (get(isEditorReadOnly) || get(contentReplacedNotice) || publishInFlight) return;
	if (autosaveTimer) clearTimeout(autosaveTimer);
	const jitter = get(editingMode).effectiveMode === 'collaborative' ? Math.floor(Math.random() * 400) : 0;
	const trigger = () => {
		cancelAutosave();
		if (get(isEditorReadOnly) || get(contentReplacedNotice) || publishInFlight) return;
		const st = get(state);
		if (!st.dirty && !st.settingsDirty) return;
		void saveDraft();
	};
	autosaveTimer = setTimeout(trigger, 2500 + jitter);
	if (!autosaveMaxTimer) {
		autosaveMaxTimer = setTimeout(trigger, 10_000);
	}
}

/**
 * Applies a remote Yjs block-tree projection into the Svelte store without
 * feeding back into Yjs or clobbering local selection if the block still exists.
 *
 * @param {Record<string, BlockNode[]>} nextTree
 * @param {boolean} [isLocalUndo=false]
 */
export function applyRemoteTree(nextTree, isLocalUndo = false) {
	const prevSelected = get(state).selected;
	const stillExists = prevSelected ? Boolean(findNode(Object.values(nextTree).flat(), prevSelected)) : true;
	state.update((s) => ({
		...s,
		tree: nextTree,
		selected: stillExists ? s.selected : null,
		dirty: isLocalUndo ? true : s.dirty,
	}));
	if (prevSelected && !stillExists && !isLocalUndo) {
		notifications.notify({ message: 'Selected block was removed by another editor.', type: 'info' });
	}
	if (isLocalUndo) {
		scheduleAutosave();
	}
}

/**
 * Adopts a peer-broadcast draft version and clears dirty flag if the local tree
 * matches the peer's saved tree hash.
 *
 * @param {number} remoteVersion
 * @param {string | null} [lastSavedHash]
 */
export function applyRemoteVersion(remoteVersion, lastSavedHash = null) {
	state.update((s) => {
		const nextVersion = Math.max(s.version, Number(remoteVersion) || 0);
		const isClean = Boolean(lastSavedHash && hashTree(s.tree) === lastSavedHash);
		return {
			...s,
			version: nextVersion,
			dirty: isClean ? false : s.dirty,
		};
	});
}

/**
 * Adopts a peer-broadcast settings version.
 *
 * @param {number} remoteVersion
 */
export function applyRemoteSettingsVersion(remoteVersion) {
	state.update((s) => ({
		...s,
		settingsVersion: Math.max(s.settingsVersion, Number(remoteVersion) || 0),
	}));
}

/**
 * Whether the floating "Layers" navigator is open (toggled from the editor
 * toolbar; rendered by Editor.svelte).
 *
 * @type {import('svelte/store').Writable<boolean>}
 */
const LAYERS_OPEN_STORAGE_KEY = 'iikiti.editor.layers.open';

/** Read the persisted open state; storage may be unavailable (private mode). */
function readLayersOpen() {
	try {
		return localStorage.getItem(LAYERS_OPEN_STORAGE_KEY) === '1';
	} catch {
		return false;
	}
}

export const layersOpen = writable(readLayersOpen());

// Persist every change so the Layers panel reopens in the same state.
layersOpen.subscribe((open) => {
	try {
		localStorage.setItem(LAYERS_OPEN_STORAGE_KEY, open ? '1' : '0');
	} catch {
		/* storage unavailable: the panel still works, it just won't persist */
	}
});

/**
 * The region currently being edited (defaults to the `main` region — the page
 * "content"). Non-active regions render as locked chrome; clicking one makes it
 * active. See Editor.svelte.
 *
 * @type {import('svelte/store').Writable<string|null>}
 */
export const activeRegion = writable(null);

/**
 * Insertion context for the shared "Add block" dialog. `null` = closed.
 *
 * - `regionId`  region to insert into (required)
 * - `parentId`  container block id, or `null` to insert at region root
 * - `position`  index within the parent's children (gap insertion); omit to append
 * - `allowedTypes` explicit list of insertable block types; empty = any
 *                (inline-category types are only offered through explicit lists)
 *
 * @typedef {object} AddBlockContext
 * @property {string} regionId
 * @property {string|null} parentId
 * @property {number} [position]
 * @property {string[]} allowedTypes
 *
 * @type {import('svelte/store').Writable<AddBlockContext|null>}
 */
export const addBlockDialog = writable(null);

/**
 * Open the shared Add block dialog at the given insertion point.
 *
 * @param {AddBlockContext} context
 */
export function openAddBlockDialog(context) {
	addBlockDialog.set(context);
}

export function closeAddBlockDialog() {
	addBlockDialog.set(null);
}

/**
 * Whether the Layout (shells) dialog is open. Separate from the add-block slot
 * so both dialogs can be opened without overwriting each other.
 *
 * @type {import('svelte/store').Writable<boolean>}
 */
export const layoutDialogOpen = writable(false);

export function openLayoutDialog() {
	layoutDialogOpen.set(true);
}

export function closeLayoutDialog() {
	layoutDialogOpen.set(false);
}

/** @param {string} key @param {unknown} value */
export function updateEditorSetting(key, value) {
	if (!key || get(isEditorReadOnly)) return;
	state.update((current) => ({
		...current,
		settingsValues: { ...current.settingsValues, [key]: value },
		settingsDirty: true,
	}));
	scheduleAutosave();
}

/**
 * Switch the settings sidebar between explicit server-provided targets.
 * Unsaved settings values must be saved before changing targets.
 * @param {{type:string,id:number|string,label:string,values?:Record<string,unknown>,version?:number,hasDraft?:boolean}} option
 */
export function switchEditorSettingsContext(option) {
	if (!option || !['page', 'template', 'site_home', 'reusable_block'].includes(option.type)) return false;
	const current = get(state);
	if (current.settingsDirty) return false;
	const options = Array.isArray(current.config['settingsContextOptions']) ? current.config['settingsContextOptions'] : [];
	if (!options.some((candidate) => candidate.type === option.type && Number(candidate.id) === Number(option.id))) return false;
	const values = option.values && typeof option.values === 'object' && !Array.isArray(option.values) ? option.values : {};
	state.update((currentState) => ({
		...currentState,
		config: {
			...currentState.config,
			settingsContextType: option.type,
			settingsContextId: Number(option.id),
			settingsLabel: option.label,
		},
		settingsValues: { ...values },
		settingsVersion: Number(option.version ?? 0) || 0,
		settingsDirty: false,
		settingsHasDraft: Boolean(option.hasDraft),
	}));

	return true;
}

function updatedSettingsContextOptions(config, current, patch) {
	const options = Array.isArray(config['settingsContextOptions']) ? config['settingsContextOptions'] : [];
	const targetType = current.config['settingsContextType'];
	const targetId = Number(current.config['settingsContextId'] ?? 0);
	return options.map((option) =>
		option.type === targetType && Number(option.id) === targetId ? { ...option, ...patch } : option
	);
}

/** @returns {Promise<{valid:boolean,error?:string,compiled?:string}>} */
export async function validateEditorCss(css) {
	const response = await fetch(`${get(apiBase)}/editor/css/validate`, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/json', ...authHeader(get(apiToken)) },
		body: JSON.stringify({ css }),
	});
	const result = await response.json().catch(() => ({}));
	if (!response.ok || typeof result.valid !== 'boolean') {
		throw new Error(result.error || 'CSS validation is unavailable.');
	}

	return result;
}

const blockElements = new Map();
export function registerBlock(id, el) {
	if (el) blockElements.set(id, el);
	else blockElements.delete(id);
}
export function getBlockElement(id) {
	return blockElements.get(id);
}

/**
 * @param {Record<string, unknown>} config
 * @param {Array<Record<string, unknown>>} blockTypesList
 */
export function init(config, blockTypesList) {
	const bt = {};
	for (const t of blockTypesList) bt[t.type] = t;
	const regionList = [];
	document
		.querySelectorAll('[data-component="BlockEditorComponent"][data-region-id]')
		.forEach((el) => {
			regionList.push({
				id: el.dataset.regionId || '',
				role: el.dataset.regionRole || '',
				name: el.dataset.regionName || '',
				allowed: (el.dataset.allowedTypes || '').split(',').map((s) => s.trim()).filter(Boolean),
			});
		});

	const parsed = parseRegions(regionList);
	state.set({
		config,
		blockTypes: bt,
		regions: regionList,
		tree: parsed,
		selected: null,
		dirty: false,
		settingsValues: { ...(config['settingsValues'] ?? {}) },
		settingsVersion: Number(config['settingsVersion'] ?? 0) || 0,
		settingsDirty: false,
		settingsHasDraft: Boolean(config['settingsHasDraft']),
		version: Number(config['version'] ?? 0) || 0,
		history: [parsed],
		historyPos: 0,
	});

	const mainRegion = regionList.find((r) => r.role === 'main');
	activeRegion.set(mainRegion?.id ?? regionList[0]?.id ?? null);

	/** @type {Window & { __iikitiSearch?: (id: string) => BlockNode | null }} */
	const w = window;
	w.__iikitiSearch = searchNode;
}

/**
 * @param {string} type
 * @param {Record<string, Record<string, unknown>>} bt
 * @returns {Record<string, unknown>}
 */
function cloneDefaultValue(value) {
	if (value === null || typeof value !== 'object') return value;
	if (typeof structuredClone === 'function') {
		return structuredClone(value);
	}
	return JSON.parse(JSON.stringify(value));
}

export function defaultContentFor(type, bt) {
	const schema = bt[type];
	if (!schema) return {};
	const schemaContent = schema.defaults && typeof schema.defaults === 'object' ? schema.defaults.content : null;
	const defaults = schemaContent && typeof schemaContent === 'object' && !Array.isArray(schemaContent)
		? cloneDefaultValue(schemaContent)
		: {};
	for (const f of (schema.contentFields ?? []) || []) {
		if ('default' in f) defaults[f.key] = cloneDefaultValue(f.default);
	}
	return defaults;
}

/**
 * @param {string} type
 * @param {Record<string, Record<string, unknown>>} bt
 * @returns {Record<string, unknown>}
 */
export function defaultElementFor(type, bt) {
	const schema = bt[type];
	if (!schema) return {};
	const defaults = {};
	for (const f of (schema.elementFields ?? []) || []) {
		if ('default' in f) defaults[f.key] = f.default;
	}
	return defaults;
}

/**
 * @param {string} parentType
 * @param {Record<string, Record<string, unknown>>} bt
 * @returns {string[]}
 */
export function allowedChildTypes(parentType, bt) {
	const schema = bt[parentType];
	if (!schema) return [];
	const types = schema.allowedChildTypes == null
		? (schema.acceptsChildren ? Object.keys(bt) : [])
		: schema.allowedChildTypes;
	return types.filter((type) => type !== 'legend' || parentType === 'fieldset');
}

/** Only this block type may sit at the root of a region (see RootContainerRule). */
const ROOT_CONTAINER_TYPE = 'container';

/**
 * Insert a new block of `type` and return its generated node id (so callers can
 * select / scroll to it).
 *
 * @param {string} regionId
 * @param {string|null} parentId
 * @param {string} type
 * @param {number} [position]
 * @returns {string|null} the new block id, or null when placement is invalid
 */
export function addBlock(regionId, parentId, type, position, initialContent = null) {
	if (get(isEditorReadOnly)) return null;
	const id = 'blk_' + crypto.randomUUID().slice(0, 12);
	let inserted = false;
	/** @type {BlockNode | null} */
	let createdNode = null;
	state.update((s) => {
		const parent = parentId ? findNode(Object.values(s.tree).flat(), parentId) : null;
		const targetPosition = position ?? (parent?.children?.length ?? (s.tree[regionId] ?? []).length);
		if (!canPlaceBlock({ tree: s.tree, blockTypes: s.blockTypes, type, parentId, position: targetPosition })) return s;
		const baseContent = defaultContentFor(type, s.blockTypes);
		const mergedContent = initialContent && typeof initialContent === 'object'
			? { ...(baseContent ?? {}), ...initialContent }
			: baseContent;
		/** @type {BlockNode} */
		const node = {
			id,
			type,
			content: mergedContent,
			element: defaultElementFor(type, s.blockTypes),
			children: s.blockTypes[type]?.acceptsChildren ? [] : undefined,
		};
		const next = insertNode(s.tree, regionId, parentId, node, position);
		inserted = true;
		createdNode = node;
		return pushHistory(s, next);
	});
	if (inserted && createdNode) {
		if (isCollabYjsActive()) {
			yAddBlock(getYDoc(), regionId, parentId, createdNode, position);
		}
		scheduleAutosave();
	}
	return inserted ? id : null;
}

/**
 * @param {string} id
 */
export function deleteBlock(id) {
	if (get(isEditorReadOnly)) return;
	state.update((s) => {
		const next = removeNode(s.tree, id);
		return pushHistory(s, next);
	});
	if (isCollabYjsActive()) {
		yDeleteBlock(getYDoc(), id);
	}
	scheduleAutosave();
}

/**
 * @param {string} id
 * @param {string|null} toParent
 * @param {number} position
 */
export function moveBlock(id, toParent, position) {
	if (get(isEditorReadOnly)) return;
	let movedRegion = '';
	let moved = false;
	state.update((s) => {
		const { node, tree: afterRemove, regionId: srcRegion } = extractNode(s.tree, id);
		if (!node) return s;
		if (!canPlaceBlock({ tree: afterRemove, blockTypes: s.blockTypes, type: node.type, parentId: toParent, position })) return s;
		const targetRegion = toParent ? findRegionFor(toParent, s) : srcRegion;
		const next = insertNode(afterRemove, targetRegion, toParent, node, position);
		movedRegion = targetRegion;
		moved = true;
		return pushHistory(s, next);
	});
	if (moved) {
		if (isCollabYjsActive()) {
			yMoveBlock(getYDoc(), id, movedRegion, toParent, position);
		}
		scheduleAutosave();
	}
}

/**
 * @param {EditorState} s
 * @param {Record<string, BlockNode[]>} next
 * @returns {EditorState}
 */
function pushHistory(s, next) {
	const nextHistory = [...s.history.slice(0, s.historyPos + 1), next];
	return { ...s, tree: next, dirty: true, history: nextHistory, historyPos: nextHistory.length - 1 };
}

/**
 * @param {string|null} parentId
 * @param {EditorState} s
 * @returns {string}
 */
function findRegionFor(parentId, s) {
	if (!parentId) return s.regions[0]?.id ?? '';
	for (const [regionId, nodes] of Object.entries(s.tree)) {
		if (findNode(nodes, parentId)) return regionId;
	}
	return s.regions[0]?.id ?? '';
}

/**
 * @param {Record<string, BlockNode[]>} tree
 * @param {string} regionId
 * @param {string|null} parentId
 * @param {BlockNode} node
 * @param {number} [position]
 * @returns {Record<string, BlockNode[]>}
 */
export function insertNode(tree, regionId, parentId, node, position) {
	// Never mutate the input tree: history snapshots share references with it.
	const regionNodes = tree[regionId] || [];

	if (!parentId) {
		const list = [...regionNodes];
		if (typeof position === 'number') list.splice(position, 0, node);
		else list.push(node);
		return { ...tree, [regionId]: list };
	}

	return { ...tree, [regionId]: regionNodes.map((n) => insertChild(n, parentId, node, position)) };
}

/**
 * @param {BlockNode} node
 * @param {string} parentId
 * @param {BlockNode} newNode
 * @param {number} [position]
 * @returns {BlockNode}
 */
function insertChild(node, parentId, newNode, position) {
	if (node.id === parentId) {
		const children = [...(node.children || [])];
		if (typeof position === 'number') children.splice(position, 0, newNode);
		else children.push(newNode);
		return { ...node, children };
	}
	if (node.children) {
		return { ...node, children: node.children.map((c) => insertChild(c, parentId, newNode, position)) };
	}
	return node;
}

/**
 * @param {Record<string, BlockNode[]>} tree
 * @param {string} id
 * @returns {Record<string, BlockNode[]>}
 */
function removeNode(tree, id) {
	const out = {};
	for (const [regionId, nodes] of Object.entries(tree)) {
		out[regionId] = (nodes || []).filter((n) => n.id !== id).map((n) => removeChild(n, id));
	}
	return out;
}

/**
 * @param {BlockNode} node
 * @param {string} id
 * @returns {BlockNode}
 */
function removeChild(node, id) {
	if (!node.children) return node;
	return {
		...node,
		children: node.children.filter((c) => c.id !== id).map((c) => removeChild(c, id)),
	};
}

/**
 * @param {Record<string, BlockNode[]>} tree
 * @param {string} id
 * @returns {{ node: BlockNode | null, tree: Record<string, BlockNode[]>, regionId: string }}
 */
function extractNode(tree, id) {
	for (const regionId of Object.keys(tree)) {
		const nodes = tree[regionId] || [];
		const found = extractFromList(nodes, id);
		if (found.node) {
			return { node: found.node, tree: { ...tree, [regionId]: found.list }, regionId };
		}
	}
	return { node: null, tree, regionId: '' };
}

/**
 * @param {BlockNode[]} nodes
 * @param {string} id
 * @returns {{ node: BlockNode | null, list: BlockNode[] }}
 */
function extractFromList(nodes, id) {
	for (let i = 0; i < nodes.length; i++) {
		if (nodes[i].id === id) {
			return { node: nodes[i], list: nodes.slice(0, i).concat(nodes.slice(i + 1)) };
		}
	}
	for (let i = 0; i < nodes.length; i++) {
		if (nodes[i].children) {
			const found = extractFromList(nodes[i].children, id);
			if (found.node) {
				return { node: found.node, list: nodes.map((n) => n === nodes[i] ? { ...n, children: found.list } : n) };
			}
		}
	}
	return { node: null, list: nodes };
}

/**
 * @param {BlockNode[] | undefined} nodes
 * @param {string} id
 * @returns {BlockNode | null}
 */
export function findNode(nodes, id) {
	if (!nodes) return null;
	for (const n of nodes) {
		if (n.id === id) return n;
		if (n.children) {
			const found = findNode(n.children, id);
			if (found) return found;
		}
	}
	return null;
}

/**
 * @param {string} id
 * @returns {BlockNode | null}
 */
export function searchNode(id) {
	const t = get(tree);
	for (const regionId of Object.keys(t)) {
		const found = findNode(t[regionId], id);
		if (found) return found;
	}
	return null;
}

/**
 * Ancestor path to a node (region root → … → node), or null when not found.
 *
 * @param {string} id
 * @returns {{ regionId: string, path: BlockNode[] } | null}
 */
export function pathToNode(id) {
	const t = get(tree);
	// Single-entry memo: sidebar decorators ask for the same node's path once per
	// field on every render, while the tree object only changes on edits.
	if (pathMemo && pathMemo.tree === t && pathMemo.id === id) return pathMemo.result;
	let result = null;
	for (const regionId of Object.keys(t)) {
		const path = [];
		if (walkPath(t[regionId], id, path)) {
			result = { regionId, path };
			break;
		}
	}
	pathMemo = { tree: t, id, result };
	return result;
}

/** @type {{ tree: unknown, id: string, result: ReturnType<typeof pathToNode> } | null} */
let pathMemo = null;

/**
 * Nearest enclosing `query` block of a node (never the node itself), or null.
 *
 * @param {BlockNode | null | undefined} node
 * @returns {BlockNode | null}
 */
export function queryAncestor(node) {
	if (!node?.id) return null;
	const found = pathToNode(node.id);
	if (!found) return null;
	for (let i = found.path.length - 1; i >= 0; i--) {
		const ancestor = found.path[i];
		if (ancestor.type === 'query' && ancestor.id !== node.id) return ancestor;
	}
	return null;
}

/**
 * Explicit insertable types for a region: its `allowed_types`, empty = any.
 *
 * @param {string} regionId
 * @param {RegionInfo[]} regs
 * @returns {string[]}
 */
export function regionAllowedTypes(regionId, regs) {
	return regs.find((r) => r.id === regionId)?.allowed ?? [];
}

/**
 * @param {BlockNode[] | undefined} nodes
 * @param {string} id
 * @param {BlockNode[]} path
 * @returns {boolean}
 */
function walkPath(nodes, id, path) {
	if (!nodes) return false;
	for (const n of nodes) {
		path.push(n);
		if (n.id === id) return true;
		if (walkPath(n.children, id, path)) return true;
		path.pop();
	}
	return false;
}

/**
 * @param {RegionInfo[]} regs
 * @returns {Record<string, BlockNode[]>}
 */
function parseRegions(regs) {
	const out = {};
	for (const r of regs) {
		const root = document.querySelector(`[data-component="BlockEditorComponent"][data-region-id="${CSS.escape(r.id)}"]`);
		if (!root) continue;
		out[r.id] = parseNodes(root);
	}
	return out;
}

/**
 * @param {Element} container
 * @returns {BlockNode[]}
 */
function parseNodes(container) {
	const nodes = [];
	for (const el of container.querySelectorAll(':scope > [data-block-type]')) {
		nodes.push(parseNode(el));
	}
	return nodes;
}

/**
 * @param {Element} el
 * @returns {BlockNode}
 */
function parseNode(el) {
	const type = el.getAttribute('data-block-type') || 'unknown';
	const id = el.getAttribute('data-block-id') || '';
	const content = safeJson(el.getAttribute('data-block-content') || null);
	const style = safeJson(el.getAttribute('data-block-style') || null);
	const element = safeJson(el.getAttribute('data-block-element') || null);
	const bindings = safeJson(el.getAttribute('data-block-bindings') || null);
	if (type === 'synced_component') {
		return { id, type, content, style, element, bindings, children: undefined };
	}
	// `query` blocks render their children per result item, so their child
	// template is hydrated from the dedicated first-item marker — a plain
	// `[data-block-children]` deep scan would absorb a nested container's
	// children wrapper (and flatten one level).
	const marker = type === 'query' ? '[data-block-item-children]' : '[data-block-children]';
	const childrenWrap = el.matches(marker) ? el : el.querySelector(marker);
	const children = childrenWrap ? parseNodes(childrenWrap) : undefined;
	return { id, type, content, style, element, bindings, children };
}

/**
 * @param {string | null} raw
 * @returns {Record<string, unknown>}
 */
function safeJson(raw) {
	if (!raw) return {};
	try {
		const v = JSON.parse(raw);
		return v && typeof v === 'object' ? v : {};
	} catch {
		return {};
	}
}

/**
 * @param {Record<string, BlockNode[]>} next
 */
export function setTree(next) {
	state.update((s) => {
		s.tree = next;
		s.dirty = true;
		s.history = s.history.slice(0, s.historyPos + 1);
		s.history.push(next);
		s.historyPos = s.history.length - 1;
		return s;
	});
}

/**
 * @param {string | null} id
 */
export function select(id) {
	state.update((s) => ({ ...s, selected: id }));
	setSelectedBlockAwareness(id, get(activeRegion));
	if (id) setSidebarMode('blocks');
}

/**
 * In-memory clipboard for copy / paste (not persisted across reloads).
 * Holds a deep snapshot of the copied block subtree.
 *
 * @type {import('svelte/store').Writable<BlockNode | null>}
 */
export const clipboard = writable(null);

/**
 * Copy a block subtree into the clipboard.
 *
 * @param {string} id
 * @returns {boolean} true when a block was found and copied
 */
export function copyBlock(id) {
	const node = searchNode(id);
	if (!node) return false;
	clipboard.set(structuredClone(node));
	return true;
}

/**
 * Paste the clipboard block according to the paste rules in blockClipboard.js.
 * Returns false when there is nothing to paste or no valid target.
 *
 * @param {string | null} selectedId
 * @param {string} regionId active region
 * @returns {boolean}
 */
export function pasteBlock(selectedId, regionId) {
	if (get(isEditorReadOnly)) return false;
	const source = get(clipboard);
	if (!source) return false;
	const s = get(state);
	const target = pasteTarget({
		selectedId,
		tree: s.tree,
		regionId,
		blockTypes: s.blockTypes,
		pastedType: source.type,
	});
	if (!target || !canPlaceBlock({
		tree: s.tree,
		blockTypes: s.blockTypes,
		type: source.type,
		parentId: target.parentId,
		position: target.position,
	})) return false;
	const node = cloneForPaste(source, () => 'blk_' + crypto.randomUUID().slice(0, 12));
	state.update((st) => pushHistory(st, insertNode(st.tree, target.regionId, target.parentId, node, target.position)));
	if (isCollabYjsActive()) {
		yAddBlock(getYDoc(), target.regionId, target.parentId, node, target.position);
	}
	scheduleAutosave();
	select(node.id);
	return true;
}

/**
 * Ids of user-defined block ids that appear more than once (Layers warning).
 *
 * @returns {Set<string>}
 */
export function duplicateBlockIds() {
	return duplicateUserIds(get(tree));
}

/** @type {{ nodeId: string|null, at: number }} */
let lastNodeUpdate = { nodeId: null, at: 0 };

/**
 * @param {string} id
 * @param {Partial<BlockNode>} patch
 */
export function updateNode(id, patch) {
	if (get(isEditorReadOnly)) return;
	const now = Date.now();
	const coalesce = lastNodeUpdate.nodeId === id && now - lastNodeUpdate.at < 400;
	lastNodeUpdate = { nodeId: id, at: now };
	state.update((s) => {
		const nextTree = updateRecursive(s.tree, id, patch);
		if (coalesce && s.history.length > 0 && s.historyPos === s.history.length - 1) {
			const nextHistory = s.history.slice();
			nextHistory[s.historyPos] = nextTree;
			return { ...s, tree: nextTree, dirty: true, history: nextHistory };
		}
		return pushHistory(s, nextTree);
	});
	if (isCollabYjsActive()) {
		yUpdateNode(getYDoc(), id, patch);
	}
	scheduleAutosave();
}

/**
 * @param {Record<string, BlockNode[]>} tree
 * @param {string} id
 * @param {Partial<BlockNode>} patch
 * @returns {Record<string, BlockNode[]>}
 */
function updateRecursive(tree, id, patch) {
	const out = {};
	for (const region of Object.keys(tree)) {
		out[region] = (tree[region] || []).map((n) => applyPatch(n, id, patch));
	}
	return out;
}

/**
 * @param {BlockNode} node
 * @param {string} id
 * @param {Partial<BlockNode>} patch
 * @returns {BlockNode}
 */
function applyPatch(node, id, patch) {
	if (node.id === id) return { ...node, ...patch };
	if (node.children) return { ...node, children: node.children.map((c) => applyPatch(c, id, patch)) };
	return node;
}

export function undo() {
	if (get(isEditorReadOnly)) return;
	if (isCollabYjsActive()) {
		getUndoManager()?.undo();
		return;
	}
	state.update((s) => {
		if (s.historyPos <= 0) return s;
		const pos = s.historyPos - 1;
		return { ...s, tree: s.history[pos], historyPos: pos, dirty: true };
	});
	scheduleAutosave();
}

export function redo() {
	if (get(isEditorReadOnly)) return;
	if (isCollabYjsActive()) {
		getUndoManager()?.redo();
		return;
	}
	state.update((s) => {
		if (s.historyPos >= s.history.length - 1) return s;
		const pos = s.historyPos + 1;
		return { ...s, tree: s.history[pos], historyPos: pos, dirty: true };
	});
	scheduleAutosave();
}

/**
 * @param {string | undefined} token
 * @returns {Record<string, string>}
 */
export function authHeader(token) {
	const config = get(state).config;
	const headers = token ? { 'X-AUTH-TOKEN': token } : {};
	if (config['apiSiteHost']) {
		headers['X-SITE-HOST'] = String(config['apiSiteHost']);
		headers['X-SITE-SCHEME'] = String(config['apiSiteScheme'] ?? 'https');
	}
	return headers;
}

/** @type {Promise<any>|null} */
let saveInFlight = null;
let publishInFlight = false;

export async function saveDraft(retryCount = 0) {
	if (get(isEditorReadOnly)) {
		return { ok: false, locked: true, conflict: false };
	}
	if (saveInFlight && retryCount === 0) return saveInFlight;
	const promise = runSaveDraft(retryCount).finally(() => {
		if (saveInFlight === promise) saveInFlight = null;
	});
	if (retryCount === 0) saveInFlight = promise;
	return promise;
}

async function runSaveDraft(retryCount = 0) {
	cancelAutosave();
	let current = get(state);
	let blockSaved = false;
	if (current.dirty) {
		autosaveStatus.set('saving');
		let res;
		try {
			res = await fetch(`${get(apiBase)}/editor/save`, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'If-Match': String(current.version),
					...authHeader(get(apiToken)),
					...getLockHeaders(),
				},
				body: JSON.stringify({
					contextType: current.config['contextType'],
					contextId: current.config['contextId'],
					tree: current.tree,
					contentLocale: current.config['contentLocale'] ?? null,
				}),
			});
		} catch {
			autosaveStatus.set('error');
			notifications.notify({ message: 'Network error while saving block draft.', type: 'error' });
			return { ok: false, conflict: false };
		}
		const data = await res.json().catch(() => ({ ok: false }));
		if (res.status === 423 || data.locked) {
			autosaveStatus.set('error');
			markLockLost(data.lockHolder ?? null);
			notifications.notify({ message: data.error ? String(data.error) : 'Editing lock was lost.', type: 'warning' });
			return data;
		}
		if (!res.ok || !data.ok || data.conflict) {
			if (data.conflict) {
				const serverEpoch = data.epoch !== undefined ? Number(data.epoch) : get(currentEpoch);
				if (serverEpoch === get(currentEpoch) && isCollabYjsActive() && retryCount < 2) {
					state.update((st) => ({ ...st, version: Number(data.version ?? st.version) }));
					await new Promise((r) => setTimeout(r, 150));
					return runSaveDraft(retryCount + 1);
				}
				contentReplacedNotice.set({
					reason: serverEpoch !== get(currentEpoch) ? 'epoch' : 'conflict',
					message: 'Another save or revision restore updated this draft. Reload the latest draft before saving.',
				});
			}
			autosaveStatus.set('error');
			notifications.notify({
				message: data.conflict
					? 'Block draft conflict – reload and retry.'
					: (data.error ? String(data.error) : 'Block draft save failed'),
				type: 'error',
			});
			return data;
		}
		blockSaved = true;
		const newVersion = Number(data.version || current.version);
		state.update((st) => ({ ...st, dirty: st.tree !== current.tree, version: newVersion }));
		if (isCollabYjsActive()) {
			const user = /** @type {Record<string, unknown>} */ (current.config['user'] ?? {});
			broadcastSavedVersion(newVersion, hashTree(current.tree), String(user['username'] ?? user['name'] ?? ''));
		}
	}

	current = get(state);
	if (current.settingsDirty) {
		autosaveStatus.set('saving');
		const result = await saveSettingsDraft(current);
		if (!result.ok) {
			autosaveStatus.set('error');
			if (result.locked) {
				markLockLost(result.lockHolder ?? null);
			} else if (result.conflict) {
				contentReplacedNotice.set({
					reason: 'conflict',
					message: 'Another save or revision restore updated these settings. Reload the latest draft before saving.',
				});
			}
			notifications.notify({
				message: result.locked
					? (result.error ? String(result.error) : 'Editing lock was lost.')
					: result.conflict
						? 'Settings draft conflict – reload and retry.'
						: result.error
							? String(result.error)
							: blockSaved ? 'Settings save failed after the block draft was saved.' : 'Settings save failed',
				type: 'error',
			});
			return result;
		}
	}
	autosaveStatus.set('saved');
	return { ok: true, version: get(state).version, conflict: false };
}

export async function publish() {
	if (publishInFlight || get(isEditorReadOnly)) return false;
	publishInFlight = true;
	cancelAutosave();
	try {
		const preCheck = await runPrePublishHooks({
			action: 'publish',
			transition: 'publish_now',
			tree: get(state).tree,
			config: get(state).config,
		});
		if (!preCheck.proceed) {
			return false;
		}
		let current = get(state);
		while (current.dirty) {
			const saved = await saveDraft();
			if (!saved.ok || saved.conflict) return false;
			current = get(state);
		}

		let res;
		try {
			res = await fetch(`${get(apiBase)}/editor/publish`, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', ...authHeader(get(apiToken)), ...getLockHeaders() },
				body: JSON.stringify({
					contextType: current.config['contextType'],
					contextId: current.config['contextId'],
					contentLocale: current.config['contentLocale'] ?? null,
				}),
			});
		} catch {
			notifications.notify({ message: 'Network error while publishing.', type: 'error' });
			return false;
		}
	const publishResult = await res.json().catch(() => ({ ok: false }));
	if (res.status === 423 || publishResult.locked) {
		markLockLost(publishResult.lockHolder ?? null);
		notifications.notify({ message: publishResult.error ? String(publishResult.error) : 'Editing lock was lost.', type: 'warning' });
		return false;
	}
	if (!res.ok || !publishResult.ok) {
		notifications.notify({ message: publishResult.error ? String(publishResult.error) : 'Block publish failed', type: 'error' });
		return false;
	}

	const publishedVersion = Number(publishResult.version ?? current.version);
	state.update((st) => ({ ...st, version: publishedVersion }));
	if (isCollabYjsActive()) {
		const user = /** @type {Record<string, unknown>} */ (current.config['user'] ?? {});
		broadcastSavedVersion(publishedVersion, hashTree(current.tree), String(user['username'] ?? user['name'] ?? ''));
	}
	current = get(state);
	if (current.settingsDirty) {
		const saved = await saveSettingsDraft(current);
		if (!saved.ok) {
			if (saved.locked) {
				markLockLost(saved.lockHolder ?? null);
			}
			notifications.notify({
				message: saved.locked
					? (saved.error ? String(saved.error) : 'Editing lock was lost.')
					: saved.conflict
						? 'Settings draft conflict – reload and retry.'
						: saved.error
							? String(saved.error)
							: 'Settings could not be saved before publishing.',
				type: 'error',
			});
			return false;
		}
		current = get(state);
	}
	if (current.settingsHasDraft) {
		const result = await publishSettings(current);
		if (!result.ok) {
			if (result.locked) {
				markLockLost(result.lockHolder ?? null);
			} else if (result.conflict) {
				contentReplacedNotice.set({
					reason: 'conflict',
					message: 'Another save or revision restore updated these settings. Reload the latest draft before saving.',
				});
			}
			notifications.notify({
				message: result.locked
					? (result.error ? String(result.error) : 'Editing lock was lost.')
					: result.conflict
						? 'Settings publish conflict – reload and retry.'
						: result.error
							? String(result.error)
							: 'Block tree published, but settings publish failed.',
				type: 'error',
			});
			return false;
		}
		current = get(state);
	}
	const otherDraftTargets = (Array.isArray(current.config['settingsContextOptions']) ? current.config['settingsContextOptions'] : [])
		.filter((option) => option && option.hasDraft && (
			option.type !== current.config['settingsContextType']
			|| Number(option.id) !== Number(current.config['settingsContextId'] ?? 0)
		));
	if (otherDraftTargets.length > 0) {
		const labels = otherDraftTargets.map((option) => option.label || option.type).join(', ');
		notifications.notify({
			message: `Unpublished settings draft still remains on: ${labels}. Switch settings target to publish it.`,
			type: 'warning',
		});
	}
	return true;
	} finally {
		publishInFlight = false;
	}
}

async function saveSettingsDraft(current) {
	let res;
	try {
		res = await fetch(`${get(apiBase)}/editor/settings/save`, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', ...authHeader(get(apiToken)), ...getLockHeaders() },
			body: JSON.stringify({
				targetType: current.config['settingsContextType'],
				targetId: current.config['settingsContextId'],
				settings: current.settingsValues,
				version: current.settingsVersion,
				contentLocale: current.config['contentLocale'] ?? null,
				roomContextType: current.config['contextType'] ?? null,
				roomContextId: current.config['contextId'] ?? null,
			}),
		});
	} catch {
		return { ok: false, error: 'Network error while saving settings draft.' };
	}
	const data = await res.json().catch(() => ({ ok: false }));
	if (!res.ok || data.conflict || data.locked) return data;
	const newSettingsVersion = Number(data.version ?? current.settingsVersion);
	state.update((st) => ({
		...st,
		config: {
			...st.config,
			settingsContextOptions: updatedSettingsContextOptions(st.config, current, {
				values: current.settingsValues,
				version: newSettingsVersion,
				hasDraft: true,
			}),
		},
		settingsDirty: st.settingsValues !== current.settingsValues,
		settingsVersion: newSettingsVersion,
		settingsHasDraft: true,
	}));
	if (isCollabYjsActive()) {
		broadcastSettingsVersion(newSettingsVersion);
	}
	return data;
}

export async function refreshPublishingStatus() {
	const cfg = get(publishingConfig);
	const url = cfg?.endpoints?.status;
	if (!url) return null;
	const res = await fetch(url, {
		credentials: 'same-origin',
		headers: { ...authHeader(get(apiToken)) },
	});
	const data = await res.json().catch(() => null);
	if (res.ok && data) {
		publishingStatusOverride.set(data);
		return data;
	}
	return null;
}

export async function selectPublishingWorkflow(workflowDefinitionId) {
	const cfg = get(publishingConfig);
	const url = cfg?.endpoints?.selectWorkflow;
	if (!url) return false;
	const res = await fetch(url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/json', ...authHeader(get(apiToken)) },
		body: JSON.stringify({ workflowDefinitionId }),
	});
	const data = await res.json().catch(() => ({}));
	if (!res.ok) {
		notifications.notify({ message: data.error ? String(data.error) : 'Could not switch workflow', type: 'error' });
		return false;
	}
	publishingStatusOverride.set(data);
	notifications.notify({ message: 'Editorial workflow updated', type: 'success' });
	return true;
}

export async function applyPublishingTransition(transition, payload = {}) {
	const cfg = get(publishingConfig);
	const base = cfg?.endpoints?.transitionBase;
	if (!base) return false;
	if (['publish_now', 'submit_for_review', 'approve', 'schedule', 'reschedule'].includes(String(transition))) {
		const preCheck = await runPrePublishHooks({
			action: 'transition',
			transition: String(transition),
			tree: get(state).tree,
			config: get(state).config,
		});
		if (!preCheck.proceed) {
			return false;
		}
	}
	const res = await fetch(`${base}/${encodeURIComponent(transition)}`, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/json', ...authHeader(get(apiToken)) },
		body: JSON.stringify(payload),
	});
	const data = await res.json().catch(() => ({}));
	if (!res.ok) {
		notifications.notify({ message: data.error ? String(data.error) : 'Transition failed', type: 'error' });
		return false;
	}
	publishingStatusOverride.set(data);
	notifications.notify({ message: `Transitioned to ${data.lifecycleState}`, type: 'success' });
	return true;
}

export async function schedulePublishing(publishAt, unpublishAt = null) {
	const cfg = get(publishingConfig);
	const url = cfg?.endpoints?.schedule;
	if (!url) return false;
	if (publishAt) {
		const preCheck = await runPrePublishHooks({
			action: 'schedule',
			transition: 'schedule',
			tree: get(state).tree,
			config: get(state).config,
		});
		if (!preCheck.proceed) {
			return false;
		}
	}
	const res = await fetch(url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/json', ...authHeader(get(apiToken)) },
		body: JSON.stringify({ publishAt: publishAt || null, unpublishAt: unpublishAt || null }),
	});
	const data = await res.json().catch(() => ({}));
	if (!res.ok) {
		notifications.notify({ message: data.error ? String(data.error) : 'Schedule update failed', type: 'error' });
		return false;
	}
	publishingStatusOverride.set(data);
	notifications.notify({ message: 'Publish schedule updated', type: 'success' });
	return true;
}

export async function cancelPublishingSchedule(target = 'all') {
	const cfg = get(publishingConfig);
	const baseUrl = cfg?.endpoints?.schedule;
	if (!baseUrl) return false;
	const url = target && target !== 'all' ? `${baseUrl}?target=${encodeURIComponent(target)}` : baseUrl;
	const res = await fetch(url, {
		method: 'DELETE',
		credentials: 'same-origin',
		headers: { ...authHeader(get(apiToken)) },
	});
	const data = await res.json().catch(() => ({}));
	if (!res.ok) {
		notifications.notify({ message: data.error ? String(data.error) : 'Could not cancel schedule', type: 'error' });
		return false;
	}
	publishingStatusOverride.set(data);
	notifications.notify({ message: 'Publish schedule cancelled', type: 'info' });
	return true;
}

export async function reopenArchivedPublishing() {
	const cfg = get(publishingConfig);
	const url = cfg?.endpoints?.reopen;
	if (!url) return false;
	const res = await fetch(url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { ...authHeader(get(apiToken)) },
	});
	const data = await res.json().catch(() => ({}));
	if (!res.ok) {
		notifications.notify({ message: data.error ? String(data.error) : 'Could not reopen item', type: 'error' });
		return false;
	}
	publishingStatusOverride.set(data);
	notifications.notify({ message: 'Reopened as draft', type: 'success' });
	return true;
}

async function publishSettings(current) {
	let res;
	try {
		res = await fetch(`${get(apiBase)}/editor/settings/publish`, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', ...authHeader(get(apiToken)), ...getLockHeaders() },
			body: JSON.stringify({
				targetType: current.config['settingsContextType'],
				targetId: current.config['settingsContextId'],
				version: current.settingsVersion,
				contentLocale: current.config['contentLocale'] ?? null,
				roomContextType: current.config['contextType'] ?? null,
				roomContextId: current.config['contextId'] ?? null,
			}),
		});
	} catch {
		return { ok: false, error: 'Network error while publishing settings.' };
	}
	const data = await res.json().catch(() => ({ ok: false }));
	if (!res.ok || data.conflict || data.locked) return data;
	const newSettingsVersion = Number(data.version ?? current.settingsVersion);
	state.update((st) => ({
		...st,
		config: {
			...st.config,
			settingsContextOptions: updatedSettingsContextOptions(st.config, current, {
				values: current.settingsValues,
				version: newSettingsVersion,
				hasDraft: Boolean(data.hasDraft),
			}),
		},
		settingsDirty: st.settingsValues !== current.settingsValues,
		settingsVersion: newSettingsVersion,
		settingsHasDraft: Boolean(data.hasDraft),
	}));
	if (isCollabYjsActive()) {
		broadcastSettingsVersion(newSettingsVersion);
	}
	return data;
}

/** @type {import('svelte/store').Writable<{ nodeId: string, kind: 'synced_component'|'pattern' } | null>} */
export const saveReusableBlockDialog = writable(null);

/** @param {string} nodeId @param {'synced_component'|'pattern'} [kind] */
export function openSaveReusableBlockDialog(nodeId, kind = 'synced') {
	saveReusableBlockDialog.set({ nodeId, kind });
}

export function closeSaveReusableBlockDialog() {
	saveReusableBlockDialog.set(null);
}

/** @type {import('svelte/store').Writable<Array<Record<string, unknown>>>} */
export const reusableBlocks = writable([]);
export const reusableBlocksLoading = writable(false);

function makeBlockId() {
	return 'blk_' + crypto.randomUUID().slice(0, 12);
}

/**
 * @param {BlockNode[]} nodes
 * @param {string} targetId
 * @param {BlockNode[]} replacement
 * @returns {{ nodes: BlockNode[], replaced: boolean }}
 */
function replaceNodeInList(nodes, targetId, replacement) {
	for (let i = 0; i < nodes.length; i++) {
		if (nodes[i].id === targetId) {
			return {
				nodes: [...nodes.slice(0, i), ...replacement, ...nodes.slice(i + 1)],
				replaced: true,
			};
		}
		if (Array.isArray(nodes[i].children)) {
			const nested = replaceNodeInList(nodes[i].children, targetId, replacement);
			if (nested.replaced) {
				return {
					nodes: nodes.map((n, idx) => (idx === i ? { ...n, children: nested.nodes } : n)),
					replaced: true,
				};
			}
		}
	}
	return { nodes, replaced: false };
}

/**
 * @param {Record<string, BlockNode[]>} treeMap
 * @param {string} targetId
 * @param {BlockNode[]} replacement
 * @returns {Record<string, BlockNode[]>}
 */
function replaceNodeInTree(treeMap, targetId, replacement) {
	for (const regionId of Object.keys(treeMap)) {
		const res = replaceNodeInList(treeMap[regionId] ?? [], targetId, replacement);
		if (res.replaced) {
			return { ...treeMap, [regionId]: res.nodes };
		}
	}
	return treeMap;
}

/**
 * @param {'synced_component'|'pattern'|null} [kind]
 * @param {string} [q]
 */
export async function fetchReusableBlocks(kind = null, q = '') {
	reusableBlocksLoading.set(true);
	try {
		const params = new URLSearchParams();
		if (kind) params.set('kind', kind);
		if (q.trim()) params.set('q', q.trim());
		const qs = params.toString();
		const res = await fetch(`${get(apiBase)}/editor/reusable-blocks${qs ? `?${qs}` : ''}`, {
			credentials: 'same-origin',
			headers: { ...authHeader(get(apiToken)) },
		});
		const data = await res.json().catch(() => ({}));
		if (res.ok && Array.isArray(data.items)) {
			reusableBlocks.set(data.items);
			return data.items;
		}
		return [];
	} catch {
		notifications.notify({ message: 'Failed to load reusable blocks.', type: 'error' });
		return [];
	} finally {
		reusableBlocksLoading.set(false);
	}
}

/**
 * @param {{ nodeId: string, title: string, kind: 'synced_component'|'pattern', category?: string, description?: string, scope?: 'site'|'global' }} payload
 */
export async function saveReusableBlock(payload) {
	if (get(isEditorReadOnly)) {
		throw new Error('Editor is in read-only mode.');
	}
	const node = searchNode(payload.nodeId);
	if (!node) {
		throw new Error('Selected block was not found.');
	}
	const normalizedKind = payload.kind === 'synced_component' ? 'synced' : payload.kind;
	const res = await fetch(`${get(apiBase)}/editor/reusable-blocks`, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/json', ...authHeader(get(apiToken)) },
		body: JSON.stringify({
			title: payload.title,
			kind: normalizedKind,
			category: payload.category || 'general',
			description: payload.description || null,
			scope: payload.scope || 'site',
			node,
		}),
	});
	const data = await res.json().catch(() => ({}));
	if (!res.ok) {
		throw new Error(data.error || 'Failed to save reusable block.');
	}

	if (normalizedKind === 'synced' && data.id) {
		const pathInfo = pathToNode(payload.nodeId);
		const isAtRegionRoot = Boolean(pathInfo && pathInfo.path.length === 1);
		const parentNode = pathInfo && pathInfo.path.length >= 2 ? pathInfo.path[pathInfo.path.length - 2] : null;
		const canReplace = isAtRegionRoot || !parentNode
			|| canPlaceBlock({ tree: get(state).tree, blockTypes: get(state).blockTypes, type: 'synced_component', parentId: parentNode.id, position: 0 });
		if (!canReplace) {
			notifications.notify({ type: 'warning', message: `Saved Synced Component "${data.title}", but left the original block in place because synced components are not allowed inside "${parentNode.type}".` });
		} else {
			const syncedId = makeBlockId();
			/** @type {BlockNode} */
			const syncedNode = {
				id: syncedId,
				type: 'synced_component',
				content: { componentId: Number(data.id) },
				element: {},
			};
			const replacement = isAtRegionRoot
				? [{ id: makeBlockId(), type: 'container', content: {}, element: {}, children: [syncedNode] }]
				: [syncedNode];
			state.update((s) => pushHistory(s, replaceNodeInTree(s.tree, payload.nodeId, replacement)));
			if (isCollabYjsActive()) {
				yReplaceNode(getYDoc(), payload.nodeId, replacement);
			}
			scheduleAutosave();
			select(syncedId);
		}
	}

	await fetchReusableBlocks();
	notifications.notify({
		type: 'success',
		message: normalizedKind === 'synced' ? `Saved Synced Component "${data.title}".` : `Saved Starter Pattern "${data.title}".`,
	});
	return data;
}

/**
 * @param {string} regionId
 * @param {string|null} parentId
 * @param {number|undefined} position
 * @param {number} componentId
 */
export function insertSyncedComponent(regionId, parentId, position, componentId) {
	if (get(isEditorReadOnly)) return null;
	const syncedId = makeBlockId();
	/** @type {BlockNode} */
	const syncedNode = {
		id: syncedId,
		type: 'synced_component',
		content: { componentId: Number(componentId) },
		element: {},
	};
	let inserted = false;
	/** @type {BlockNode | null} */
	let insertedNode = null;
	state.update((s) => {
		const nodeToInsert = !parentId
			? { id: makeBlockId(), type: 'container', content: {}, element: {}, children: [syncedNode] }
			: syncedNode;
		if (parentId && !canPlaceBlock({ tree: s.tree, blockTypes: s.blockTypes, type: 'synced_component', parentId, position: position ?? 0 })) {
			return s;
		}
		inserted = true;
		insertedNode = nodeToInsert;
		return pushHistory(s, insertNode(s.tree, regionId, parentId, nodeToInsert, position));
	});
	if (inserted && insertedNode) {
		if (isCollabYjsActive()) {
			yAddBlock(getYDoc(), regionId, parentId, insertedNode, position);
		}
		scheduleAutosave();
	}
	return inserted ? syncedId : null;
}

/**
 * @param {string} regionId
 * @param {string|null} parentId
 * @param {number|undefined} position
 * @param {BlockNode[]} nodes
 */
export function insertPatternNodes(regionId, parentId, position, nodes) {
	if (get(isEditorReadOnly) || !Array.isArray(nodes) || nodes.length === 0) return null;
	const cloned = nodes.map((n) => cloneForPaste(n, makeBlockId));
	let firstId = null;
	/** @type {Array<{ node: BlockNode, pos: number|undefined }>} */
	const added = [];
	state.update((s) => {
		let nextTree = s.tree;
		let cursor = position;
		for (const item of cloned) {
			const toInsert = !parentId && item.type !== 'container'
				? { id: makeBlockId(), type: 'container', content: {}, element: {}, children: [item] }
				: item;
			if (!canPlaceBlock({ tree: nextTree, blockTypes: s.blockTypes, type: toInsert.type, parentId, position: cursor ?? 0 })) {
				continue;
			}
			if (!firstId) firstId = toInsert.id;
			added.push({ node: toInsert, pos: cursor });
			nextTree = insertNode(nextTree, regionId, parentId, toInsert, cursor);
			if (typeof cursor === 'number') cursor += 1;
		}
		if (!firstId) return s;
		return pushHistory(s, nextTree);
	});
	if (firstId) {
		if (isCollabYjsActive()) {
			for (const entry of added) {
				yAddBlock(getYDoc(), regionId, parentId, entry.node, entry.pos);
			}
		}
		scheduleAutosave();
	}
	return firstId;
}

/**
 * @param {number} componentId
 */
export async function expandReusableBlock(componentId) {
	const res = await fetch(`${get(apiBase)}/editor/reusable-blocks/${Number(componentId)}/expand`, {
		credentials: 'same-origin',
		headers: { ...authHeader(get(apiToken)) },
	});
	const data = await res.json().catch(() => ({}));
	if (!res.ok || !Array.isArray(data.nodes)) {
		throw new Error(data.error || 'Failed to expand synced component.');
	}
	return data.nodes;
}

/** @type {Set<string>} */
const detachingNodes = new Set();

/**
 * @param {string} nodeId
 */
export async function detachSyncedComponent(nodeId) {
	if (get(isEditorReadOnly) || detachingNodes.has(nodeId)) return false;
	const node = searchNode(nodeId);
	if (!node || node.type !== 'synced_component') return false;
	const componentId = Number(node.content?.componentId ?? 0);
	if (!componentId) return false;
	detachingNodes.add(nodeId);
	let expanded;
	try {
		expanded = await expandReusableBlock(componentId);
	} catch (err) {
		detachingNodes.delete(nodeId);
		notifications.notify({ type: 'error', message: err instanceof Error ? err.message : 'Failed to detach synced component.' });
		return false;
	}
	try {
		const currentNode = searchNode(nodeId);
		if (!currentNode || currentNode.type !== 'synced_component') {
			return false;
		}
		if (expanded.length === 0) {
			deleteBlock(nodeId);
			return true;
		}
		const pathInfo = pathToNode(nodeId);
		const isAtRegionRoot = Boolean(pathInfo && pathInfo.path.length === 1);
		const cloned = expanded.map((n) => cloneForPaste(n, makeBlockId));
		const replacement = isAtRegionRoot
			? cloned.map((n) => (n.type === 'container' ? n : { id: makeBlockId(), type: 'container', content: {}, element: {}, children: [n] }))
			: cloned;
		state.update((s) => pushHistory(s, replaceNodeInTree(s.tree, nodeId, replacement)));
		if (isCollabYjsActive()) {
			yReplaceNode(getYDoc(), nodeId, replacement);
		}
		scheduleAutosave();
		if (replacement[0]?.id) select(replacement[0].id);
		notifications.notify({ type: 'info', message: 'Detached Synced Component into local blocks.' });
		return true;
	} finally {
		detachingNodes.delete(nodeId);
	}
}

/**
 * Adopts a server-saved draft tree (e.g. from AI authoring apply) into local
 * state, Yjs CRDT (if active), and peer version broadcasts without triggering
 * a redundant autosave.
 *
 * @param {Record<string, BlockNode[]>} nextTree
 * @param {number} nextVersion
 */
export function applyServerDraftTree(nextTree, nextVersion) {
	cancelAutosave();
	const clonedTree = structuredClone(nextTree ?? {});
	const parsedVersion = Number(nextVersion) || 0;
	const treeHash = hashTree(clonedTree);

	if (isCollabYjsActive()) {
		yReplaceTree(getYDoc(), clonedTree);
	}

	state.update((s) => {
		const prevSelected = s.selected;
		const stillExists = prevSelected ? Boolean(findNode(Object.values(clonedTree).flat(), prevSelected)) : true;
		if (isCollabYjsActive()) {
			return {
				...s,
				tree: clonedTree,
				selected: stillExists ? prevSelected : null,
				version: Math.max(s.version, parsedVersion),
				dirty: false,
			};
		}
		const baseHistory = Array.isArray(s.history) ? s.history.slice(0, (s.historyPos ?? -1) + 1) : [];
		const nextHistory = [...baseHistory.slice(-49), clonedTree];
		return {
			...s,
			tree: clonedTree,
			selected: stillExists ? prevSelected : null,
			version: Math.max(s.version, parsedVersion),
			dirty: false,
			history: nextHistory,
			historyPos: nextHistory.length - 1,
		};
	});

	broadcastSavedVersion(Math.max(get(state).version, parsedVersion), treeHash);
}

/**
 * Expose a narrow document facade on `window.iikiti.editor.document` so opt-in
 * editor plugins can read context and apply server-validated draft trees.
 */
export function installDocumentApi() {
	if (typeof window === 'undefined') return;
	const w = /** @type {any} */ (window);
	w.iikiti = w.iikiti || {};
	w.iikiti.editor = w.iikiti.editor || {};
	w.iikiti.editor.document = {
		getContext: () => {
			const s = get(state);
			const cfg = s.config ?? {};
			const token = typeof cfg['apiToken'] === 'string' ? cfg['apiToken'] : '';
			return {
				contextType: String(cfg['contextType'] ?? 'template'),
				contextId: Number(cfg['contextId'] ?? 0),
				contentLocale: typeof cfg['contentLocale'] === 'string' && cfg['contentLocale'] ? cfg['contentLocale'] : null,
				version: s.version,
				apiBase: String(cfg['apiBase'] ?? '/api'),
				apiToken: token,
				authHeaders: authHeader(token),
				lockHeaders: getLockHeaders(),
				readOnly: get(isEditorReadOnly),
			};
		},
		getTree: () => structuredClone(get(state).tree),
		getActiveRegion: () => get(activeRegion),
		getSelected: () => get(state).selected,
		select: (blockId) => select(blockId ? String(blockId) : null),
		getRegions: () => structuredClone(get(state).regions),
		updateBlockContent: (id, patch) => {
			if (!id || !patch || typeof patch !== 'object') return;
			const targetId = String(id);
			const existing = findNode(Object.values(get(state).tree).flat(), targetId);
			if (!existing) return;
			updateNode(targetId, { content: { ...(existing.content ?? {}), ...patch } });
		},
		insertBlock: (regionId, parentId, type, position, initialContent = null) => {
			return addBlock(regionId, parentId ?? null, type, position, initialContent);
		},
		subscribeTree: (cb) => {
			if (typeof cb !== 'function') return () => {};
			return tree.subscribe((value) => cb(value));
		},
		applyServerDraftTree,
		reloadLatest: () => void reloadEditorLatest(),
	};
	markReady('editor.document');
}
