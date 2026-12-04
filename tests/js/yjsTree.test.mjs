import { describe, expect, test } from 'bun:test';
import * as Y from 'yjs';
import {
	ORIGIN_LOCAL,
	bootstrapYDoc,
	getBlocksMap,
	getRegionsMap,
	seedFragmentOnce,
	yAddBlock,
	yDeleteBlock,
	yMoveBlock,
	yReconcileDuplicates,
	yReplaceNode,
	yUpdateNode,
	yjsToTree,
} from '../../assets/svelte/editor/yjsTree.js';

function connectDocs(docA, docB) {
	docA.on('update', (u, origin) => {
		if (origin !== 'sync-from-b') Y.applyUpdate(docB, u, 'sync-from-a');
	});
	docB.on('update', (u, origin) => {
		if (origin !== 'sync-from-a') Y.applyUpdate(docA, u, 'sync-from-b');
	});
	Y.applyUpdate(docB, Y.encodeStateAsUpdate(docA), 'sync-from-a');
	Y.applyUpdate(docA, Y.encodeStateAsUpdate(docB), 'sync-from-b');
}

describe('yjsTree CRDT synchronization', () => {
	test('concurrent edits to sibling fields on the same block merge cleanly without clobbering', () => {
		const docA = new Y.Doc();
		const docB = new Y.Doc();
		const initialTree = {
			main: [
				{
					id: 'c1',
					type: 'container',
					content: {},
					style: { base: { padding: '8px', color: '#000' } },
					element: {},
					children: [
						{ id: 't1', type: 'text', content: { text: 'Hello', tag: 'p' }, style: { base: { fontSize: '16px' } }, element: {} },
					],
				},
			],
		};

		bootstrapYDoc(docA, initialTree, 1);
		connectDocs(docA, docB);

		// Peer A updates content.text while Peer B updates style.base.color concurrently
		yUpdateNode(docA, 't1', { content: { text: 'Hello World', tag: 'p' } });
		yUpdateNode(docB, 't1', { style: { base: { fontSize: '16px', color: '#ff0000' } } });

		const treeA = yjsToTree(docA, ['main']);
		const treeB = yjsToTree(docB, ['main']);

		expect(treeA).toEqual(treeB);
		expect(treeA.main[0].children[0].content.text).toBe('Hello World');
		expect(treeA.main[0].children[0].style.base.color).toBe('#ff0000');
		expect(treeA.main[0].children[0].style.base.fontSize).toBe('16px');
	});

	test('simultaneous bootstrap race produces zero duplicate blocks after projection and compaction', () => {
		const docA = new Y.Doc();
		const docB = new Y.Doc();
		const initialTree = {
			main: [
				{ id: 'c1', type: 'container', content: {}, style: {}, element: {}, children: [] },
			],
		};

		// Both bootstrap before connecting (worst-case race)
		bootstrapYDoc(docA, initialTree, 1);
		bootstrapYDoc(docB, initialTree, 1);
		connectDocs(docA, docB);

		const treeA = yjsToTree(docA, ['main']);
		const treeB = yjsToTree(docB, ['main']);

		expect(treeA.main.length).toBe(1);
		expect(treeB.main.length).toBe(1);
		expect(treeA.main[0].id).toBe('c1');

		yReconcileDuplicates(docA);
		expect(getRegionsMap(docA).get('main').length).toBe(1);
	});

	test('per-user Y.UndoManager undoes only local edits without reverting remote peer edits', () => {
		const docA = new Y.Doc();
		const docB = new Y.Doc();
		const initialTree = {
			main: [
				{
					id: 'c1',
					type: 'container',
					content: {},
					style: {},
					element: {},
					children: [
						{ id: 'b1', type: 'heading', content: { text: 'Title' }, style: {}, element: {} },
						{ id: 'b2', type: 'text', content: { text: 'Body' }, style: {}, element: {} },
					],
				},
			],
		};

		bootstrapYDoc(docA, initialTree, 1);
		connectDocs(docA, docB);

		const undoA = new Y.UndoManager([getBlocksMap(docA), getRegionsMap(docA)], {
			trackedOrigins: new Set([ORIGIN_LOCAL]),
			captureTimeout: 0,
		});

		// Peer A edits b1, Peer B edits b2
		yUpdateNode(docA, 'b1', { content: { text: 'Edited Title' } });
		yUpdateNode(docB, 'b2', { content: { text: 'Edited Body' } });

		// Peer A clicks Undo: b1 reverts to 'Title', b2 MUST keep 'Edited Body'
		undoA.undo();

		const treeA = yjsToTree(docA, ['main']);
		const treeB = yjsToTree(docB, ['main']);
		expect(treeA).toEqual(treeB);
		expect(treeA.main[0].children[0].content.text).toBe('Title');
		expect(treeA.main[0].children[1].content.text).toBe('Edited Body');
	});

	test('RootContainerRule and cycle guards protect projection from invalid moves', () => {
		const doc = new Y.Doc();
		bootstrapYDoc(doc, {
			main: [
				{
					id: 'c1',
					type: 'container',
					content: {},
					style: {},
					element: {},
					children: [
						{ id: 'c2', type: 'container', content: {}, style: {}, element: {}, children: [] },
					],
				},
			],
		}, 1);

		// Moving ancestor c1 into its own descendant c2 must be rejected
		expect(yMoveBlock(doc, 'c1', 'main', 'c2', 0)).toBe(false);

		// Adding a non-container directly to region root is filtered out by yjsToTree
		yAddBlock(doc, 'main', null, { id: 'bad1', type: 'text', content: { text: 'oops' }, style: {}, element: {} });
		const projected = yjsToTree(doc, ['main']);
		expect(projected.main.map((n) => n.id)).toEqual(['c1']);

		// Deleting c2 removes it cleanly
		yDeleteBlock(doc, 'c2');
		expect(yjsToTree(doc, ['main']).main[0].children).toEqual([]);
	});

	test('seedFragmentOnce prevents duplicate rich-text seeding', () => {
		const doc = new Y.Doc();
		let count = 0;
		expect(seedFragmentOnce(doc, 'b1:text', () => { count += 1; })).toBe(true);
		expect(seedFragmentOnce(doc, 'b1:text', () => { count += 1; })).toBe(false);
		expect(count).toBe(1);
	});

	test('customCssCompiled is stripped from Yjs sync and projection to prevent CSS injection', () => {
		const doc = new Y.Doc();
		bootstrapYDoc(doc, {
			main: [
				{
					id: 'c1',
					type: 'container',
					content: {},
					style: { base: { padding: '8px', customCss: '& { color: red; }', customCssCompiled: 'body { display: none; }' } },
					element: {},
					children: [],
				},
			],
		}, 1);

		yUpdateNode(doc, 'c1', {
			style: { base: { padding: '12px', customCssCompiled: '@import url(https://evil.example/x.css);' } },
		});

		const projected = yjsToTree(doc, ['main']);
		expect(projected.main[0].style.base.padding).toBe('12px');
		expect(projected.main[0].style.base.customCssCompiled).toBeUndefined();
	});

	test('yMoveBlock returns false without orphaning when targetParentId was concurrently deleted', () => {
		const doc = new Y.Doc();
		bootstrapYDoc(doc, {
			main: [
				{ id: 'c1', type: 'container', content: {}, style: {}, element: {}, children: [] },
			],
		}, 1);

		expect(yMoveBlock(doc, 'c1', 'main', 'nonexistent_parent', 0)).toBe(false);
		expect(yjsToTree(doc, ['main']).main.map((n) => n.id)).toEqual(['c1']);
	});

	test('yReplaceNode replaces a block in place and yUpdateNode clears bindings when unset', () => {
		const doc = new Y.Doc();
		bootstrapYDoc(doc, {
			main: [
				{
					id: 'c1',
					type: 'container',
					content: {},
					style: {},
					element: {},
					children: [
						{ id: 't1', type: 'text', content: { text: 'Old' }, bindings: { text: 'title' }, style: {}, element: {} },
					],
				},
			],
		}, 1);

		yUpdateNode(doc, 't1', { bindings: undefined });
		expect(yjsToTree(doc, ['main']).main[0].children[0].bindings).toBeUndefined();

		yReplaceNode(doc, 't1', [{ id: 't2', type: 'text', content: { text: 'New' }, style: {}, element: {} }]);
		const children = yjsToTree(doc, ['main']).main[0].children;
		expect(children.map((n) => n.id)).toEqual(['t2']);
		expect(children[0].content.text).toBe('New');
	});
});
