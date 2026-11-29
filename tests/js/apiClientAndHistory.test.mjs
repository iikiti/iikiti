import { afterEach, expect, test } from 'bun:test';
import { ApiClient } from '../../assets/svelte/shared/lib/api.js';
import { addBlock, canRedo, canUndo, init, redo, tree, undo } from '../../assets/svelte/editor/state.js';
import { get } from 'svelte/store';

const originalFetch = globalThis.fetch;

afterEach(() => {
	globalThis.fetch = originalFetch;
});

test('ApiClient normalizes duplicate /api prefixes and supports convenience HTTP methods', async () => {
	const calls = [];
	globalThis.fetch = async (url, options) => {
		calls.push({ url, method: options?.method ?? 'GET', headers: options?.headers ?? {}, body: options?.body ?? null });
		return new Response(JSON.stringify({ ok: true }), {
			status: 200,
			headers: { 'Content-Type': 'application/json' },
		});
	};

	const api = new ApiClient('test-token', '/api');
	await api.get('/api/admin/pages');
	await api.post('/admin/pages', { title: 'Home' });
	await api.put('/api/admin/pages/1', { title: 'Updated' });
	await api.patch('/admin/pages/1', { title: 'Patched' });
	await api.delete('/api/admin/pages/1');

	expect(calls.map((c) => `${c.method} ${c.url}`)).toEqual([
		'GET /api/admin/pages',
		'POST /api/admin/pages',
		'PUT /api/admin/pages/1',
		'PATCH /api/admin/pages/1',
		'DELETE /api/admin/pages/1',
	]);
	expect(calls[0].headers['X-AUTH-TOKEN']).toBe('test-token');

	const customApi = new ApiClient('token-2', '/custom-api');
	await customApi.get('/custom-api/items');
	await customApi.get('/other');
	expect(calls.slice(5).map((c) => c.url)).toEqual(['/custom-api/items', '/custom-api/other']);
});

test('undo and redo stay aligned after a branching edit', () => {
	globalThis.window = globalThis.window ?? {};
	globalThis.CSS = globalThis.CSS ?? { escape: (s) => s };
	globalThis.document = {
		querySelector: () => null,
		querySelectorAll: () => [
			{
				dataset: { regionId: 'main', regionRole: 'main', regionName: 'Main', allowedTypes: '' },
				children: [],
			},
		],
	};

	init(
		{},
		[
			{ type: 'container', acceptsChildren: true, allowedChildren: ['heading'] },
			{ type: 'heading', acceptsChildren: false },
		],
	);

	const containerId = addBlock('main', null, 'container', 0);
	addBlock('main', containerId, 'heading', 0);
	expect(get(tree).main[0].children.length).toBe(1);
	expect(get(canUndo)).toBe(true);

	undo();
	expect(get(tree).main[0].children.length).toBe(0);
	expect(get(canRedo)).toBe(true);

	// Branching edit discards the undone heading and appends a fresh heading at the new head.
	const branchedId = addBlock('main', containerId, 'heading', 0);
	expect(get(tree).main[0].children.length).toBe(1);
	expect(get(tree).main[0].children[0].id).toBe(branchedId);
	expect(get(canRedo)).toBe(false);
	expect(get(canUndo)).toBe(true);

	undo();
	expect(get(tree).main[0].children.length).toBe(0);
	redo();
	expect(get(tree).main[0].children.length).toBe(1);
	expect(get(tree).main[0].children[0].id).toBe(branchedId);
});
