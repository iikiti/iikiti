import { describe, expect, test } from 'bun:test';
import { get } from 'svelte/store';
import * as Y from 'yjs';
import { bootstrapYDoc, yjsToTree, yReplaceTree } from '../../assets/svelte/editor/yjsTree.js';
import { applyServerDraftTree, currentVersion, dirty, tree } from '../../assets/svelte/editor/state.js';

describe('editor document API & Yjs tree replacement', () => {
	test('yReplaceTree replaces entire Yjs tree in a single transaction', () => {
		const ydoc = new Y.Doc();
		bootstrapYDoc(ydoc, {
			main: [
				{ id: 'blk_old', type: 'container', content: {}, element: {}, children: [] },
			],
		});

		let txCount = 0;
		ydoc.on('afterTransaction', () => {
			txCount += 1;
		});

		yReplaceTree(ydoc, {
			main: [
				{
					id: 'blk_new',
					type: 'container',
					content: {},
					element: {},
					children: [
						{ id: 'blk_h1', type: 'heading', content: { level: '2', text: 'AI Hero' }, element: {}, children: [] },
					],
				},
			],
		});

		expect(txCount).toBe(1);
		const projected = yjsToTree(ydoc, ['main']);
		expect(projected.main.length).toBe(1);
		expect(projected.main[0].id).toBe('blk_new');
		expect(projected.main[0].children[0].content.text).toBe('AI Hero');
	});

	test('applyServerDraftTree updates non-Yjs tree, version, and history without crashing', () => {
		const nextTree = {
			main: [
				{ id: 'blk_ai1', type: 'container', content: {}, element: {}, children: [] },
			],
		};

		expect(() => applyServerDraftTree(nextTree, 7)).not.toThrow();
		expect(get(tree).main[0].id).toBe('blk_ai1');
		expect(get(currentVersion)).toBe(7);
		expect(get(dirty)).toBe(false);
	});
});
