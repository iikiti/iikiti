import * as Y from 'yjs';

/**
 * Transaction origins for Yjs block-tree mutations so Svelte store observers
 * never feed remote/undo/reconcile updates back into Yjs.
 */
export const ORIGIN_LOCAL = 'iikiti:local';
export const ORIGIN_UNDO = 'iikiti:undo';
export const ORIGIN_BOOTSTRAP = 'iikiti:bootstrap';
export const ORIGIN_META = 'iikiti:meta';
export const ORIGIN_RECONCILE = 'iikiti:reconcile';

const SCHEMA_VERSION = 1;

/**
 * Computes a deterministic, lightweight hash of a block tree for matching
 * local state against `meta.lastSavedHash` after a peer saves.
 *
 * @param {Record<string, unknown>} tree
 * @returns {string}
 */
export function hashTree(tree) {
	const str = JSON.stringify(tree ?? {});
	let h = 2166136261;
	for (let i = 0; i < str.length; i++) {
		h ^= str.charCodeAt(i);
		h = Math.imul(h, 16777619);
	}
	return (h >>> 0).toString(16);
}

/**
 * @param {Y.Doc} ydoc
 * @returns {Y.Map<unknown>}
 */
export function getMetaMap(ydoc) {
	return ydoc.getMap('meta');
}

/**
 * @param {Y.Doc} ydoc
 * @returns {Y.Map<Y.Array<string>>}
 */
export function getRegionsMap(ydoc) {
	return ydoc.getMap('regions');
}

/**
 * @param {Y.Doc} ydoc
 * @returns {Y.Map<Y.Map<unknown>>}
 */
export function getBlocksMap(ydoc) {
	return ydoc.getMap('blocks');
}

/**
 * @param {Y.Doc} ydoc
 * @returns {Y.Map<boolean>}
 */
export function getSeededFragmentsMap(ydoc) {
	return ydoc.getMap('seededFragments');
}

/**
 * Atomically marks a rich-text fragment key as seeded if it has not been seeded
 * yet. Prevents two users opening the same rich-text block simultaneously from
 * double-inserting the initial HTML.
 *
 * @param {Y.Doc} ydoc
 * @param {string} fragKey
 * @param {() => void} seedFn
 * @returns {boolean} true if this call performed the seeding
 */
export function seedFragmentOnce(ydoc, fragKey, seedFn) {
	if (!ydoc || !fragKey) return false;
	const seeded = getSeededFragmentsMap(ydoc);
	if (seeded.get(fragKey) === true) return false;
	let didSeed = false;
	ydoc.transact(() => {
		if (seeded.get(fragKey) === true) return;
		seeded.set(fragKey, true);
		seedFn();
		didSeed = true;
	}, ORIGIN_BOOTSTRAP);
	return didSeed;
}

const STRIPPED_STYLE_KEYS = new Set(['customCssCompiled']);

/**
 * Converts a plain JS object into a Y.Map (1 level deep).
 *
 * @param {Record<string, unknown> | undefined | null} obj
 * @param {Set<string>} [skipKeys]
 * @returns {Y.Map<unknown>}
 */
function objectToYMap(obj, skipKeys) {
	const map = new Y.Map();
	if (obj && typeof obj === 'object' && !Array.isArray(obj)) {
		for (const [k, v] of Object.entries(obj)) {
			if (v !== undefined && !skipKeys?.has(k)) {
				map.set(k, structuredClone(v));
			}
		}
	}
	return map;
}

/**
 * Converts a responsive `style` object (`{ base: {...}, sm: {...} }`) into a
 * nested Y.Map of breakpoint Y.Maps so concurrent edits to different CSS
 * properties or breakpoints merge without clobbering. Strips `customCssCompiled`
 * so remote Yjs peers cannot inject compiled CSS into other browsers.
 *
 * @param {Record<string, unknown> | undefined | null} styleObj
 * @returns {Y.Map<unknown>}
 */
function styleToYMap(styleObj) {
	const outer = new Y.Map();
	if (styleObj && typeof styleObj === 'object' && !Array.isArray(styleObj)) {
		for (const [bp, layer] of Object.entries(styleObj)) {
			if (layer && typeof layer === 'object' && !Array.isArray(layer)) {
				outer.set(bp, objectToYMap(/** @type {Record<string, unknown>} */ (layer), STRIPPED_STYLE_KEYS));
			} else if (layer !== undefined && !STRIPPED_STYLE_KEYS.has(bp)) {
				outer.set(bp, structuredClone(layer));
			}
		}
	}
	return outer;
}

/**
 * Writes a single block node and its descendants into `blocksMap`.
 *
 * @param {Y.Map<Y.Map<unknown>>} blocksMap
 * @param {any} node
 * @param {string} regionId
 * @param {string|null} parentId
 */
function writeNodeRecursive(blocksMap, node, regionId, parentId) {
	if (!node || typeof node.id !== 'string' || !node.id) return;
	const yBlock = new Y.Map();
	yBlock.set('id', node.id);
	yBlock.set('type', String(node.type ?? 'container'));
	yBlock.set('regionId', regionId);
	yBlock.set('parentId', parentId ?? null);
	if (node.renderMode !== undefined) yBlock.set('renderMode', node.renderMode);
	if (node.cacheMode !== undefined) yBlock.set('cacheMode', node.cacheMode);
	if (node.cacheGroupId !== undefined) yBlock.set('cacheGroupId', node.cacheGroupId);

	yBlock.set('content', objectToYMap(node.content));
	yBlock.set('style', styleToYMap(node.style));
	yBlock.set('element', objectToYMap(node.element));
	yBlock.set('bindings', objectToYMap(node.bindings));

	const childIds = new Y.Array();
	const children = Array.isArray(node.children) ? node.children : [];
	if (children.length > 0) {
		const ids = [];
		for (const child of children) {
			if (child && typeof child.id === 'string' && child.id) {
				ids.push(child.id);
				writeNodeRecursive(blocksMap, child, regionId, node.id);
			}
		}
		if (ids.length > 0) {
			childIds.insert(0, ids);
		}
	}
	yBlock.set('children', childIds);
	blocksMap.set(node.id, yBlock);
}

/**
 * Deterministic bootstrap of a Y.Doc after `SyncStep2` (`collabSynced === true`).
 * If another peer has already bootstrapped the room, returns `{ seeded: false }`
 * so the caller hydrates local state from Yjs instead of overwriting it.
 *
 * @param {Y.Doc} ydoc
 * @param {Record<string, any[]>} initialTree
 * @param {number} initialVersion
 * @param {number} [settingsVersion=0]
 * @returns {{ seeded: boolean }}
 */
export function bootstrapYDoc(ydoc, initialTree, initialVersion = 0, settingsVersion = 0) {
	const meta = getMetaMap(ydoc);
	if (meta.get('bootstrapped') === true) {
		return { seeded: false };
	}

	ydoc.transact(() => {
		if (meta.get('bootstrapped') === true) return;
		meta.set('bootstrapped', true);
		meta.set('schemaVersion', SCHEMA_VERSION);
		meta.set('draftVersion', Number(initialVersion) || 0);
		meta.set('settingsVersion', Number(settingsVersion) || 0);

		const regionsMap = getRegionsMap(ydoc);
		const blocksMap = getBlocksMap(ydoc);

		for (const [regionId, nodes] of Object.entries(initialTree ?? {})) {
			const yRegion = new Y.Array();
			const rootIds = [];
			for (const node of Array.isArray(nodes) ? nodes : []) {
				if (node && typeof node.id === 'string' && node.id) {
					rootIds.push(node.id);
					writeNodeRecursive(blocksMap, node, regionId, null);
				}
			}
			if (rootIds.length > 0) {
				yRegion.insert(0, rootIds);
			}
			regionsMap.set(regionId, yRegion);
		}
	}, ORIGIN_BOOTSTRAP);

	return { seeded: true };
}

/**
 * Replaces the entire normalized Y.Doc block tree in a single local transaction
 * (used when adopting a server-validated draft tree such as AI authoring apply).
 *
 * @param {Y.Doc} ydoc
 * @param {Record<string, any[]>} nextTree
 */
export function yReplaceTree(ydoc, nextTree) {
	if (!ydoc) return;
	ydoc.transact(() => {
		const regionsMap = getRegionsMap(ydoc);
		const blocksMap = getBlocksMap(ydoc);

		for (const key of Array.from(blocksMap.keys())) {
			blocksMap.delete(key);
		}
		for (const key of Array.from(regionsMap.keys())) {
			regionsMap.delete(key);
		}

		for (const [regionId, nodes] of Object.entries(nextTree ?? {})) {
			const yRegion = new Y.Array();
			const rootIds = [];
			for (const node of Array.isArray(nodes) ? nodes : []) {
				if (node && typeof node.id === 'string' && node.id) {
					rootIds.push(node.id);
					writeNodeRecursive(blocksMap, node, regionId, null);
				}
			}
			if (rootIds.length > 0) {
				yRegion.insert(0, rootIds);
			}
			regionsMap.set(regionId, yRegion);
		}
	}, ORIGIN_LOCAL);
}

/**
 * Converts a Y.Map into a plain JS object.
 *
 * @param {unknown} maybeMap
 * @returns {Record<string, unknown>}
 */
function yMapToObject(maybeMap, skipKeys) {
	if (!(maybeMap instanceof Y.Map)) return {};
	/** @type {Record<string, unknown>} */
	const out = {};
	for (const [k, v] of maybeMap.entries()) {
		if (skipKeys?.has(k)) continue;
		if (v instanceof Y.Map) {
			out[k] = yMapToObject(v, skipKeys);
		} else if (v instanceof Y.Array) {
			out[k] = v.toArray();
		} else {
			out[k] = structuredClone(v);
		}
	}
	return out;
}

/**
 * Projects a normalized Y.Doc into a plain JS block tree (`Record<string, BlockNode[]>`).
 *
 * Corruption guards:
 * - Global `visited` Set prevents duplicate rendering from simultaneous bootstrap races
 *   and prevents infinite loops from concurrent cyclic moves.
 * - Skips dangling block IDs that were concurrently deleted by another peer.
 * - Enforces `RootContainerRule` (only `container` blocks at region root).
 *
 * @param {Y.Doc} ydoc
 * @param {string[]} [regionIds]
 * @returns {Record<string, any[]>}
 */
export function yjsToTree(ydoc, regionIds = []) {
	const regionsMap = getRegionsMap(ydoc);
	const blocksMap = getBlocksMap(ydoc);
	const visited = new Set();

	/** @type {Set<string>} */
	const allRegions = new Set(regionIds);
	for (const key of regionsMap.keys()) {
		allRegions.add(key);
	}

	/**
	 * @param {string} blockId
	 * @param {boolean} isRoot
	 * @returns {any | null}
	 */
	function buildNode(blockId, isRoot) {
		if (visited.has(blockId)) return null;
		const yBlock = blocksMap.get(blockId);
		if (!(yBlock instanceof Y.Map)) return null;

		const type = String(yBlock.get('type') ?? '');
		if (!type) return null;
		if (isRoot && type !== 'container') return null;

		visited.add(blockId);

		/** @type {Record<string, unknown>} */
		const node = {
			id: String(yBlock.get('id') ?? blockId),
			type,
			content: yMapToObject(yBlock.get('content')),
			style: yMapToObject(yBlock.get('style'), STRIPPED_STYLE_KEYS),
			element: yMapToObject(yBlock.get('element')),
		};

		const bindings = yMapToObject(yBlock.get('bindings'));
		if (Object.keys(bindings).length > 0) {
			node.bindings = bindings;
		}
		if (yBlock.has('renderMode') && yBlock.get('renderMode') !== undefined) {
			node.renderMode = yBlock.get('renderMode');
		}
		if (yBlock.has('cacheMode') && yBlock.get('cacheMode') !== undefined) {
			node.cacheMode = yBlock.get('cacheMode');
		}
		if (yBlock.has('cacheGroupId') && yBlock.get('cacheGroupId') !== undefined) {
			node.cacheGroupId = yBlock.get('cacheGroupId');
		}

		const yChildren = yBlock.get('children');
		if (yChildren instanceof Y.Array && yChildren.length > 0) {
			const children = [];
			for (const childId of yChildren.toArray()) {
				if (typeof childId === 'string') {
					const built = buildNode(childId, false);
					if (built) children.push(built);
				}
			}
			node.children = children;
		} else if (type === 'container' || type === 'form' || type === 'fieldset' || type === 'query' || type === 'heading') {
			node.children = [];
		}

		return node;
	}

	/** @type {Record<string, any[]>} */
	const result = {};
	for (const regionId of allRegions) {
		const yRegion = regionsMap.get(regionId);
		const list = [];
		if (yRegion instanceof Y.Array) {
			for (const rootId of yRegion.toArray()) {
				if (typeof rootId === 'string') {
					const built = buildNode(rootId, true);
					if (built) list.push(built);
				}
			}
		}
		result[regionId] = list;
	}

	return result;
}

/**
 * Compacts duplicate block IDs out of region/children Y.Arrays (e.g. after a
 * simultaneous sub-millisecond bootstrap race). Should be invoked only by the
 * lowest-clientID peer.
 *
 * @param {Y.Doc} ydoc
 * @returns {boolean} true if any duplicates were removed
 */
export function yReconcileDuplicates(ydoc) {
	const regionsMap = getRegionsMap(ydoc);
	const blocksMap = getBlocksMap(ydoc);
	const seen = new Set();
	let mutated = false;

	/**
	 * @param {Y.Array<string>} yArr
	 */
	function dedupArray(yArr) {
		const arr = yArr.toArray();
		for (let i = arr.length - 1; i >= 0; i--) {
			const id = arr[i];
			// Keep first occurrence by scanning forward first
			if (arr.indexOf(id) !== i || seen.has(id) || !blocksMap.has(id)) {
				yArr.delete(i, 1);
				mutated = true;
			}
		}
		for (const id of yArr.toArray()) {
			seen.add(id);
		}
	}

	ydoc.transact(() => {
		for (const yRegion of regionsMap.values()) {
			if (yRegion instanceof Y.Array) {
				dedupArray(yRegion);
			}
		}
		for (const yBlock of blocksMap.values()) {
			if (yBlock instanceof Y.Map) {
				const yChildren = yBlock.get('children');
				if (yChildren instanceof Y.Array) {
					dedupArray(yChildren);
				}
			}
		}
	}, ORIGIN_RECONCILE);

	return mutated;
}

/**
 * Adds a block node to a region root or parent container in Yjs.
 *
 * @param {Y.Doc} ydoc
 * @param {string} regionId
 * @param {string|null} parentId
 * @param {any} node
 * @param {number} [position]
 */
export function yAddBlock(ydoc, regionId, parentId, node, position) {
	if (!ydoc || !node || !node.id) return;
	ydoc.transact(() => {
		const blocksMap = getBlocksMap(ydoc);
		const regionsMap = getRegionsMap(ydoc);
		writeNodeRecursive(blocksMap, node, regionId, parentId);

		let targetArr;
		if (parentId) {
			const parentBlock = blocksMap.get(parentId);
			if (!(parentBlock instanceof Y.Map)) return;
			targetArr = parentBlock.get('children');
			if (!(targetArr instanceof Y.Array)) {
				targetArr = new Y.Array();
				parentBlock.set('children', targetArr);
			}
		} else {
			targetArr = regionsMap.get(regionId);
			if (!(targetArr instanceof Y.Array)) {
				targetArr = new Y.Array();
				regionsMap.set(regionId, targetArr);
			}
		}

		const idx = typeof position === 'number' && position >= 0 && position <= targetArr.length
			? position
			: targetArr.length;
		targetArr.insert(idx, [node.id]);
	}, ORIGIN_LOCAL);
}

/**
 * Removes all occurrences of `blockId` from a Y.Array.
 *
 * @param {Y.Array<string>} yArr
 * @param {string} blockId
 */
function removeIdFromYArray(yArr, blockId) {
	const arr = yArr.toArray();
	for (let i = arr.length - 1; i >= 0; i--) {
		if (arr[i] === blockId) {
			yArr.delete(i, 1);
		}
	}
}

/**
 * Deletes a block and all its descendants from Yjs.
 *
 * @param {Y.Doc} ydoc
 * @param {string} blockId
 */
export function yDeleteBlock(ydoc, blockId) {
	if (!ydoc || !blockId) return;
	ydoc.transact(() => {
		const blocksMap = getBlocksMap(ydoc);
		const regionsMap = getRegionsMap(ydoc);

		// Remove from any region or parent children array
		for (const yRegion of regionsMap.values()) {
			if (yRegion instanceof Y.Array) {
				removeIdFromYArray(yRegion, blockId);
			}
		}
		for (const yBlock of blocksMap.values()) {
			if (yBlock instanceof Y.Map) {
				const yChildren = yBlock.get('children');
				if (yChildren instanceof Y.Array) {
					removeIdFromYArray(yChildren, blockId);
				}
			}
		}

		// Recursively delete block and its descendants
		const stack = [blockId];
		const visited = new Set();
		while (stack.length > 0) {
			const id = stack.pop();
			if (!id || visited.has(id)) continue;
			visited.add(id);
			const yBlock = blocksMap.get(id);
			if (yBlock instanceof Y.Map) {
				const yChildren = yBlock.get('children');
				if (yChildren instanceof Y.Array) {
					for (const childId of yChildren.toArray()) {
						if (typeof childId === 'string') stack.push(childId);
					}
				}
			}
			blocksMap.delete(id);
		}
	}, ORIGIN_LOCAL);
}

/**
 * Checks whether `candidateDescendantId` is inside `ancestorId`'s subtree.
 *
 * @param {Y.Map<Y.Map<unknown>>} blocksMap
 * @param {string} ancestorId
 * @param {string} candidateDescendantId
 * @returns {boolean}
 */
function isDescendant(blocksMap, ancestorId, candidateDescendantId) {
	if (ancestorId === candidateDescendantId) return true;
	const stack = [ancestorId];
	const visited = new Set();
	while (stack.length > 0) {
		const id = stack.pop();
		if (!id || visited.has(id)) continue;
		visited.add(id);
		const yBlock = blocksMap.get(id);
		if (!(yBlock instanceof Y.Map)) continue;
		const yChildren = yBlock.get('children');
		if (yChildren instanceof Y.Array) {
			for (const childId of yChildren.toArray()) {
				if (childId === candidateDescendantId) return true;
				if (typeof childId === 'string') stack.push(childId);
			}
		}
	}
	return false;
}

/**
 * Moves a block to a new parent/region/position in Yjs, guarding against cycles.
 *
 * @param {Y.Doc} ydoc
 * @param {string} blockId
 * @param {string} targetRegionId
 * @param {string|null} targetParentId
 * @param {number} [targetPosition]
 * @returns {boolean}
 */
export function yMoveBlock(ydoc, blockId, targetRegionId, targetParentId, targetPosition) {
	if (!ydoc || !blockId) return false;
	const blocksMap = getBlocksMap(ydoc);
	const yBlock = blocksMap.get(blockId);
	if (!(yBlock instanceof Y.Map)) return false;

	if (targetParentId) {
		if (!(blocksMap.get(targetParentId) instanceof Y.Map)) return false;
		if (isDescendant(blocksMap, blockId, targetParentId)) return false;
	}

	ydoc.transact(() => {
		const regionsMap = getRegionsMap(ydoc);

		for (const yRegion of regionsMap.values()) {
			if (yRegion instanceof Y.Array) {
				removeIdFromYArray(yRegion, blockId);
			}
		}
		for (const b of blocksMap.values()) {
			if (b instanceof Y.Map) {
				const yChildren = b.get('children');
				if (yChildren instanceof Y.Array) {
					removeIdFromYArray(yChildren, blockId);
				}
			}
		}

		let targetArr;
		if (targetParentId) {
			const parentBlock = blocksMap.get(targetParentId);
			if (!(parentBlock instanceof Y.Map)) return;
			targetArr = parentBlock.get('children');
			if (!(targetArr instanceof Y.Array)) {
				targetArr = new Y.Array();
				parentBlock.set('children', targetArr);
			}
		} else {
			targetArr = regionsMap.get(targetRegionId);
			if (!(targetArr instanceof Y.Array)) {
				targetArr = new Y.Array();
				regionsMap.set(targetRegionId, targetArr);
			}
		}

		const idx = typeof targetPosition === 'number' && targetPosition >= 0 && targetPosition <= targetArr.length
			? targetPosition
			: targetArr.length;
		targetArr.insert(idx, [blockId]);
		yBlock.set('regionId', targetRegionId);
		yBlock.set('parentId', targetParentId ?? null);
	}, ORIGIN_LOCAL);

	return true;
}

/**
 * Diffs a plain JS object into an existing Y.Map so only changed keys are
 * written (preserving concurrent edits to sibling keys).
 *
 * @param {Y.Map<unknown>} yMap
 * @param {Record<string, unknown>} nextObj
 */
function diffObjectIntoYMap(yMap, nextObj, skipKeys) {
	const nextKeys = new Set(Object.keys(nextObj).filter((k) => !skipKeys?.has(k)));
	for (const existingKey of Array.from(yMap.keys())) {
		if (!nextKeys.has(existingKey)) {
			yMap.delete(existingKey);
		}
	}
	for (const [k, v] of Object.entries(nextObj)) {
		if (skipKeys?.has(k)) continue;
		if (v === undefined) {
			yMap.delete(k);
			continue;
		}
		const prev = yMap.get(k);
		if (JSON.stringify(prev) !== JSON.stringify(v)) {
			yMap.set(k, structuredClone(v));
		}
	}
}

/**
 * Diffs a responsive `style` object into a nested breakpoint Y.Map.
 *
 * @param {Y.Map<unknown>} yStyle
 * @param {Record<string, unknown>} nextStyle
 */
function diffStyleIntoYMap(yStyle, nextStyle) {
	const nextBps = new Set(Object.keys(nextStyle).filter((k) => !STRIPPED_STYLE_KEYS.has(k)));
	for (const existingBp of Array.from(yStyle.keys())) {
		if (!nextBps.has(existingBp)) {
			yStyle.delete(existingBp);
		}
	}
	for (const [bp, layer] of Object.entries(nextStyle)) {
		if (STRIPPED_STYLE_KEYS.has(bp)) continue;
		if (layer && typeof layer === 'object' && !Array.isArray(layer)) {
			let yLayer = yStyle.get(bp);
			if (!(yLayer instanceof Y.Map)) {
				yLayer = new Y.Map();
				yStyle.set(bp, yLayer);
			}
			diffObjectIntoYMap(yLayer, /** @type {Record<string, unknown>} */ (layer), STRIPPED_STYLE_KEYS);
		} else if (layer === undefined) {
			yStyle.delete(bp);
		} else {
			yStyle.set(bp, structuredClone(layer));
		}
	}
}

/**
 * Updates fields on an existing block in Yjs using field-level diffing so
 * concurrent edits to sibling fields merge without clobbering.
 *
 * @param {Y.Doc} ydoc
 * @param {string} blockId
 * @param {Record<string, unknown>} patch
 */
export function yUpdateNode(ydoc, blockId, patch) {
	if (!ydoc || !blockId || !patch || typeof patch !== 'object') return;
	const blocksMap = getBlocksMap(ydoc);
	const yBlock = blocksMap.get(blockId);
	if (!(yBlock instanceof Y.Map)) return;

	ydoc.transact(() => {
		if (patch.content && typeof patch.content === 'object' && !Array.isArray(patch.content)) {
			let yContent = yBlock.get('content');
			if (!(yContent instanceof Y.Map)) {
				yContent = new Y.Map();
				yBlock.set('content', yContent);
			}
			diffObjectIntoYMap(yContent, /** @type {Record<string, unknown>} */ (patch.content));
		}
		if (patch.style && typeof patch.style === 'object' && !Array.isArray(patch.style)) {
			let yStyle = yBlock.get('style');
			if (!(yStyle instanceof Y.Map)) {
				yStyle = new Y.Map();
				yBlock.set('style', yStyle);
			}
			diffStyleIntoYMap(yStyle, /** @type {Record<string, unknown>} */ (patch.style));
		}
		if (patch.element && typeof patch.element === 'object' && !Array.isArray(patch.element)) {
			let yElement = yBlock.get('element');
			if (!(yElement instanceof Y.Map)) {
				yElement = new Y.Map();
				yBlock.set('element', yElement);
			}
			diffObjectIntoYMap(yElement, /** @type {Record<string, unknown>} */ (patch.element));
		}
		if (Object.prototype.hasOwnProperty.call(patch, 'bindings')) {
			let yBindings = yBlock.get('bindings');
			if (!(yBindings instanceof Y.Map)) {
				yBindings = new Y.Map();
				yBlock.set('bindings', yBindings);
			}
			if (patch.bindings && typeof patch.bindings === 'object' && !Array.isArray(patch.bindings)) {
				diffObjectIntoYMap(yBindings, /** @type {Record<string, unknown>} */ (patch.bindings));
			} else {
				diffObjectIntoYMap(yBindings, {});
			}
		}
		for (const scalarKey of ['renderMode', 'cacheMode', 'cacheGroupId', 'type']) {
			if (Object.prototype.hasOwnProperty.call(patch, scalarKey)) {
				if (patch[scalarKey] === undefined) {
					yBlock.delete(scalarKey);
				} else {
					yBlock.set(scalarKey, patch[scalarKey]);
				}
			}
		}
	}, ORIGIN_LOCAL);
}

/**
 * Replaces a single block node in-place with one or more replacement nodes
 * (used when saving/detaching synced components).
 *
 * @param {Y.Doc} ydoc
 * @param {string} targetId
 * @param {any[]} replacementNodes
 */
export function yReplaceNode(ydoc, targetId, replacementNodes) {
	if (!ydoc || !targetId) return;
	const blocksMap = getBlocksMap(ydoc);
	const regionsMap = getRegionsMap(ydoc);
	const yTarget = blocksMap.get(targetId);
	if (!(yTarget instanceof Y.Map)) return;

	const regionId = String(yTarget.get('regionId') ?? '');
	const parentId = yTarget.get('parentId') ? String(yTarget.get('parentId')) : null;

	ydoc.transact(() => {
		let containerArr = null;
		if (parentId) {
			const parentBlock = blocksMap.get(parentId);
			if (parentBlock instanceof Y.Map && parentBlock.get('children') instanceof Y.Array) {
				containerArr = parentBlock.get('children');
			}
		} else if (regionId && regionsMap.get(regionId) instanceof Y.Array) {
			containerArr = regionsMap.get(regionId);
		}
		if (!containerArr) return;

		const arr = containerArr.toArray();
		const idx = arr.indexOf(targetId);
		if (idx < 0) return;

		const newIds = [];
		for (const rep of replacementNodes) {
			if (rep && typeof rep.id === 'string' && rep.id) {
				writeNodeRecursive(blocksMap, rep, regionId, parentId);
				newIds.push(rep.id);
			}
		}
		containerArr.delete(idx, 1);
		if (newIds.length > 0) {
			containerArr.insert(idx, newIds);
		}

		// Delete old target and its descendants
		const stack = [targetId];
		const visited = new Set();
		while (stack.length > 0) {
			const id = stack.pop();
			if (!id || visited.has(id)) continue;
			visited.add(id);
			const b = blocksMap.get(id);
			if (b instanceof Y.Map && b.get('children') instanceof Y.Array) {
				for (const cid of b.get('children').toArray()) {
					if (typeof cid === 'string') stack.push(cid);
				}
			}
			blocksMap.delete(id);
		}
	}, ORIGIN_LOCAL);
}
