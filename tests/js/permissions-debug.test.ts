import { describe, expect, it } from 'bun:test';
import { ApiClient } from '../../assets/svelte/shared/lib/api.js';

describe('ApiClient permissions debug & impersonation_read_only', () => {
	it('builds query strings for getPermissionMatrix', async () => {
		const calls: string[] = [];
		const origFetch = globalThis.fetch;
		globalThis.fetch = (async (url: string) => {
			calls.push(url);
			return new Response(JSON.stringify({ roles: [], userGroups: [] }), {
				status: 200,
				headers: { 'content-type': 'application/json' },
			});
		}) as any;

		try {
			const client = new ApiClient('v2_test', '/api');
			await client.getPermissionMatrix({ siteId: 5, userId: 12, search: 'editor', objectType: 'page' });
			expect(calls[0]).toBe('/api/admin/security/permissions/matrix?siteId=5&userId=12&search=editor&objectType=page');
		} finally {
			globalThis.fetch = origFetch;
		}
	});

	it('wires explainAccess, searchPermissionObjects, and impersonation endpoints', async () => {
		const calls: Array<{ url: string; method: string }> = [];
		const origFetch = globalThis.fetch;
		globalThis.fetch = (async (url: string, init?: RequestInit) => {
			calls.push({ url, method: init?.method ?? 'GET' });
			return new Response(JSON.stringify({ ok: true }), {
				status: 200,
				headers: { 'content-type': 'application/json' },
			});
		}) as any;

		try {
			const client = new ApiClient('v2_test', '/api');
			await client.explainAccess({ userId: 2, siteId: 1, objectType: 'Page', action: 'read' });
			await client.searchPermissionObjects({ objectType: 'page', siteId: 1, search: 'home' });
			await client.getImpersonationStatus();
			await client.startImpersonation({ targetUserId: 2, reason: 'Check', ttlSeconds: 300 });
			await client.exitImpersonation();
			await client.getImpersonationSessions(25);
			await client.revokeImpersonationSession(9);

			expect(calls).toEqual([
				{ url: '/api/admin/security/permissions/explain', method: 'POST' },
				{ url: '/api/admin/security/permissions/objects?objectType=page&siteId=1&search=home', method: 'GET' },
				{ url: '/api/admin/security/impersonation/status', method: 'GET' },
				{ url: '/api/admin/security/impersonation/start', method: 'POST' },
				{ url: '/api/admin/security/impersonation/exit', method: 'POST' },
				{ url: '/api/admin/security/impersonation/sessions?limit=25', method: 'GET' },
				{ url: '/api/admin/security/impersonation/sessions/9/revoke', method: 'POST' },
			]);
		} finally {
			globalThis.fetch = origFetch;
		}
	});

	it('throws friendly error on 403 impersonation_read_only without redirecting', async () => {
		const origFetch = globalThis.fetch;
		globalThis.fetch = (async () => {
			return new Response(
				JSON.stringify({ error: 'Impersonation sessions are strictly read-only.', code: 'impersonation_read_only' }),
				{ status: 403, headers: { 'content-type': 'application/json' } },
			);
		}) as any;

		try {
			const client = new ApiClient('v2_imp', '/api');
			let caught: any = null;
			try {
				await client.post('/admin/roles', { name: 'Test' });
			} catch (e) {
				caught = e;
			}
			expect(caught).not.toBeNull();
			expect(caught.status).toBe(403);
			expect(caught.code).toBe('impersonation_read_only');
			expect(caught.message).toContain('Read-only View As');

			const res = await client.requestWithResponse('/admin/roles', { method: 'POST' });
			expect(res.status).toBe(403);
			expect(res.data?.readOnlyImpersonation).toBe(true);
		} finally {
			globalThis.fetch = origFetch;
		}
	});
});
