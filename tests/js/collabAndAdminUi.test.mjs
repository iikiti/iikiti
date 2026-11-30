import { afterEach, expect, test } from 'bun:test';
import { get } from 'svelte/store';
import { ApiClient } from '../../assets/svelte/shared/lib/api.js';
import { connectCollab, disconnectCollab, collabStatus, collabSynced } from '../../assets/svelte/editor/collab.js';
import { contentReplacedNotice, currentEpoch } from '../../assets/svelte/editor/state.js';

const originalFetch = globalThis.fetch;

afterEach(() => {
	disconnectCollab();
	contentReplacedNotice.set(null);
	globalThis.fetch = originalFetch;
});

test('ApiClient.parsePaged parses page from hydra:view @id and falls back to fallbackPage', () => {
	const client = new ApiClient('/api', () => '');
	const fromHydra = client.parsePaged(
		{
			'hydra:member': [{ id: 1 }],
			'hydra:totalItems': 50,
			'hydra:itemsPerPage': 10,
			'hydra:view': { '@id': '/api/admin/pages?page=3&itemsPerPage=10' },
		},
		1,
	);
	expect(fromHydra.currentPage).toBe(3);
	expect(fromHydra.totalItems).toBe(50);
	expect(fromHydra.itemsPerPage).toBe(10);

	const fromFallback = client.parsePaged(
		{
			items: [{ id: 2 }],
			totalItems: 12,
			itemsPerPage: 25,
		},
		4,
	);
	expect(fromFallback.currentPage).toBe(4);
	expect(fromFallback.totalItems).toBe(12);
});

test('connectCollab sets contentReplacedNotice on 409 and resets collabSynced on disconnect', async () => {
	contentReplacedNotice.set(null);
	globalThis.fetch = async () =>
		new Response(
			JSON.stringify({
				contentReplaced: { authorLabel: 'Admin' },
				epoch: 9,
			}),
			{ status: 409, headers: { 'Content-Type': 'application/json' } },
		);

	await connectCollab({
		contextType: 'object',
		contextId: 12,
		apiBase: '/api',
		epoch: get(currentEpoch),
	});

	expect(get(collabSynced)).toBe(false);
	expect(get(collabStatus)).toBe('polling');
	expect(get(contentReplacedNotice)?.reason).toBe('epoch');
	expect(get(contentReplacedNotice)?.message).toContain('Admin');

	disconnectCollab();
	expect(get(collabStatus)).toBe('disconnected');
	expect(get(collabSynced)).toBe(false);
});
