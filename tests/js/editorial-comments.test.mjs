import { describe, expect, test } from 'bun:test';
import { splitMentions, statusFilter, fetchOpenThreads } from '../../plugins/iikiti-editorial-comments/assets/editor/EditorialCommentsStore.js';

describe('editorial-comments store helpers', () => {
	test('splitMentions highlights @usernames and ignores email addresses', () => {
		const parts = splitMentions('Hey @alice, email foo@example.com or ask @bob.smith!');
		const mentions = parts.filter((p) => p.type === 'mention').map((p) => p.value);
		expect(mentions).toEqual(['@alice', '@bob.smith']);
	});

	test('fetchOpenThreads queries status=open regardless of statusFilter', async () => {
		const requestedUrls = [];
		const originalFetch = globalThis.fetch;
		const originalWindow = globalThis.window;

		statusFilter.set('resolved');
		globalThis.window = {
			iikiti: {
				editor: {
					document: {
						getContext: () => ({
							contextType: 'object',
							contextId: 42,
							apiBase: '/api',
							authHeaders: {},
						}),
					},
					blockBadges: { refresh: () => {} },
				},
			},
		};
		globalThis.fetch = async (url) => {
			requestedUrls.push(String(url));
			return new Response(JSON.stringify({
				threads: [
					{ id: 1, status: 'open', blockId: 'b1' },
					{ id: 2, status: 'resolved', blockId: 'b2' },
				],
				counts: { openThreads: 1, resolvedThreads: 1, byBlock: { b1: 1 } },
			}), { status: 200 });
		};

		try {
			const open = await fetchOpenThreads();
			expect(requestedUrls[0]).toContain('status=open');
			expect(open.map((t) => t.id)).toEqual([1]);
		} finally {
			globalThis.fetch = originalFetch;
			globalThis.window = originalWindow;
			statusFilter.set('open');
		}
	});
});
