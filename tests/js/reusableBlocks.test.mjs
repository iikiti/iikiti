import { test, expect } from 'bun:test';
import {
	switchEditorSettingsContext,
	insertSyncedComponent,
	insertPatternNodes,
	openSaveReusableBlockDialog,
	saveReusableBlockDialog,
	closeSaveReusableBlockDialog,
	tree,
	init,
} from '../../assets/svelte/editor/state.js';
import { get } from 'svelte/store';

function bootstrapEditor() {
	globalThis.window = globalThis.window ?? {};
	globalThis.CSS = globalThis.CSS ?? { escape: (s) => s };
	globalThis.document = {
		querySelector: () => null,
		querySelectorAll: () => [
			{
				dataset: {
					regionId: 'main',
					regionRole: 'main',
					regionName: 'Main',
					allowedTypes: '',
				},
				children: [],
			},
		],
	};

	init(
		{
			settingsContextType: 'template',
			settingsContextId: 10,
			settingsContextOptions: [
				{ type: 'template', id: 10, label: 'Template', values: {}, version: 1, hasDraft: false },
				{ type: 'reusable_block', id: 42, label: 'Component Settings', values: { title: 'CTA' }, version: 2, hasDraft: true },
			],
		},
		[
			{ type: 'container', acceptsChildren: true, allowedChildren: ['heading', 'text', 'synced_component'] },
			{ type: 'heading', acceptsChildren: false },
			{ type: 'synced_component', acceptsChildren: false },
		],
	);
}

test('switchEditorSettingsContext supports reusable_block target', () => {
	bootstrapEditor();
	const ok = switchEditorSettingsContext({
		type: 'reusable_block',
		id: 42,
		label: 'Component Settings',
		values: { title: 'CTA' },
		version: 2,
		hasDraft: true,
	});
	expect(ok).toBe(true);
});

test('insertSyncedComponent wraps in container when inserted at region root', () => {
	bootstrapEditor();
	const id = insertSyncedComponent('main', null, 0, 99);
	expect(id).toBeTruthy();

	let currentTree = {};
	const unsub = tree.subscribe((v) => {
		currentTree = v;
	});
	unsub();

	expect(currentTree.main.length).toBe(1);
	expect(currentTree.main[0].type).toBe('container');
	expect(currentTree.main[0].children.length).toBe(1);
	expect(currentTree.main[0].children[0].type).toBe('synced_component');
	expect(currentTree.main[0].children[0].content.componentId).toBe(99);
});

test('insertPatternNodes clones nodes with fresh generated IDs and wraps non-container roots', () => {
	bootstrapEditor();
	const firstId = insertPatternNodes('main', null, 0, [
		{ id: 'blk_orig1', type: 'heading', content: { text: 'Hello' } },
	]);
	expect(firstId).toBeTruthy();
	expect(firstId).not.toBe('blk_orig1');

	let currentTree = {};
	const unsub = tree.subscribe((v) => {
		currentTree = v;
	});
	unsub();

	expect(currentTree.main.length).toBe(1);
	expect(currentTree.main[0].type).toBe('container');
	expect(currentTree.main[0].children[0].id).not.toBe('blk_orig1');
	expect(currentTree.main[0].children[0].content.text).toBe('Hello');
});

test('openSaveReusableBlockDialog defaults to synced kind matching backend constant', () => {
	bootstrapEditor();
	openSaveReusableBlockDialog('blk_sample');
	expect(get(saveReusableBlockDialog)).toEqual({ nodeId: 'blk_sample', kind: 'synced' });
	closeSaveReusableBlockDialog();
	expect(get(saveReusableBlockDialog)).toBeNull();
});
