import { describe, expect, test } from 'bun:test';
import { ApiClient } from '../../assets/svelte/shared/lib/api.js';
import { sanitizeAdminHref } from '../../assets/svelte/shared/lib/referenceUrl.js';

describe('ApiClient cross-entity reference helpers', () => {
	test('getReferenceImpact builds expected query URL with auth headers and allSites', async () => {
		const calls = [];
		const originalFetch = globalThis.fetch;
		globalThis.fetch = async (url, init) => {
			calls.push({ url: String(url), init });
			return new Response(JSON.stringify({ totalCount: 1, liveCount: 1, items: [] }), {
				status: 200,
				headers: { 'Content-Type': 'application/json' },
			});
		};

		try {
			const api = new ApiClient('test-token', '/api', false, 'example.com', 'https');
			const res = await api.getReferenceImpact('page', 42, 'delete', { limit: 25, offset: 0, allSites: true });
			expect(res.totalCount).toBe(1);
			expect(calls[0].url).toBe('/api/admin/references/impact?targetType=page&targetId=42&action=delete&limit=25&offset=0&allSites=1');
			expect(calls[0].init.headers['X-AUTH-TOKEN']).toBe('test-token');
			expect(calls[0].init.headers['X-SITE-HOST']).toBe('example.com');
		} finally {
			globalThis.fetch = originalFetch;
		}
	});

	test('getOutgoingReferences, getBrokenReferences, getReferenceCounts, and rebuildReferences', async () => {
		const calls = [];
		const originalFetch = globalThis.fetch;
		globalThis.fetch = async (url, init) => {
			calls.push({ url: String(url), init });
			return new Response(JSON.stringify({ ok: true, counts: { 'page:1': { usedByCount: 2, brokenOutgoingCount: 0 } } }), {
				status: 200,
				headers: { 'Content-Type': 'application/json' },
			});
		};

		try {
			const api = new ApiClient('test-token', '/api', false, 'example.com', 'https');
			await api.getOutgoingReferences('page', 7, { brokenOnly: true });
			await api.getBrokenReferences({ sourceType: 'page', targetType: 'internal_path', reason: 'target_deleted', page: 2, limit: 20 });
			const counts = await api.getReferenceCounts([{ type: 'page', id: '1' }]);
			await api.rebuildReferences({ sourceType: 'page' });

			expect(calls[0].url).toBe('/api/admin/references/outgoing?sourceType=page&sourceId=7&brokenOnly=1');
			expect(calls[1].url).toBe('/api/admin/references/broken?page=2&limit=20&sourceType=page&targetType=internal_path&reason=target_deleted');
			expect(counts.counts['page:1'].usedByCount).toBe(2);
			expect(calls[2].init.method).toBe('POST');
			expect(JSON.parse(calls[2].init.body)).toEqual({ items: [{ type: 'page', id: '1' }] });
			expect(calls[3].url).toBe('/api/admin/references/rebuild');
			expect(calls[3].init.method).toBe('POST');
			expect(JSON.parse(calls[3].init.body)).toEqual({ sourceType: 'page' });
		} finally {
			globalThis.fetch = originalFetch;
		}
	});
});

describe('sanitizeAdminHref', () => {
	test('allows hash routes and root-relative paths only', () => {
		expect(sanitizeAdminHref('#/content/pages?id=42')).toBe('#/content/pages?id=42');
		expect(sanitizeAdminHref('/admin/pages/42')).toBe('/admin/pages/42');
		expect(sanitizeAdminHref('javascript:alert(1)')).toBeNull();
		expect(sanitizeAdminHref('data:text/html,<script>alert(1)</script>')).toBeNull();
		expect(sanitizeAdminHref('//evil.example/phish')).toBeNull();
		expect(sanitizeAdminHref('https://evil.example')).toBeNull();
		expect(sanitizeAdminHref('')).toBeNull();
		expect(sanitizeAdminHref(null)).toBeNull();
	});
});
