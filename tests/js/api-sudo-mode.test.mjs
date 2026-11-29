import { test, expect, beforeEach, afterEach } from 'bun:test';
import { ApiClient } from '../../assets/svelte/shared/lib/api.js';

let originalFetch;
let originalWindow;
let originalXhr;
let assignedUrls;

beforeEach(() => {
	assignedUrls = [];
	originalFetch = globalThis.fetch;
	originalWindow = globalThis.window;
	originalXhr = globalThis.XMLHttpRequest;
	globalThis.window = {
		location: {
			href: 'https://consumer.example.test/admin',
			assign: (url) => {
				assignedUrls.push(url);
			},
		},
	};
});

afterEach(() => {
	globalThis.fetch = originalFetch;
	globalThis.window = originalWindow;
	globalThis.XMLHttpRequest = originalXhr;
});

test('request clears token and redirects to safe cross-origin API reauthUrl with siteHost on 403 reauthentication_required', async () => {
	globalThis.fetch = async () => ({
		ok: false,
		status: 403,
		statusText: 'Forbidden',
		headers: { get: () => 'application/json' },
		json: async () => ({ code: 'reauthentication_required', error: 'Recent authentication required.', reauthUrl: '/login' }),
	});

	const api = new ApiClient('secret-token', 'https://api.example.test/api', false, 'tenant.example.test', 'https');
	await expect(api.request('/admin/plugins', { method: 'POST', body: '{}' })).rejects.toThrow('403: Recent authentication required.');

	expect(api.token).toBe('');
	expect(assignedUrls).toEqual(['https://api.example.test/login?siteHost=tenant.example.test']);
});

test('request rejects protocol-relative, backslash, or external reauthUrl and falls back to /login', async () => {
	for (const unsafeUrl of ['//evil.example/phish', '/\\evil.example/phish', 'https://evil.example/phish']) {
		assignedUrls = [];
		globalThis.fetch = async () => ({
			ok: false,
			status: 403,
			statusText: 'Forbidden',
			headers: { get: () => 'application/json' },
			json: async () => ({ code: 'reauthentication_required', error: 'Recent authentication required.', reauthUrl: unsafeUrl }),
		});

		const api = new ApiClient('secret-token', '/api', false, 'site.example.test', 'https');
		await expect(api.request('/admin/plugins')).rejects.toThrow('403');
		expect(assignedUrls).toEqual(['https://consumer.example.test/login?siteHost=site.example.test']);
	}
});

test('request preserves token and does not redirect on ordinary 403 or non-JSON 403 responses', async () => {
	globalThis.fetch = async () => ({
		ok: false,
		status: 403,
		statusText: 'Forbidden',
		headers: { get: () => 'application/json' },
		json: async () => ({ error: 'Forbidden' }),
	});
	const api = new ApiClient('secret-token', '/api', false, 'site.example.test', 'https');
	await expect(api.request('/admin/plugins')).rejects.toThrow('403: Forbidden');
	expect(api.token).toBe('secret-token');
	expect(assignedUrls).toEqual([]);

	globalThis.fetch = async () => ({
		ok: false,
		status: 403,
		statusText: 'Forbidden',
		headers: { get: () => 'text/html' },
		json: async () => {
			throw new SyntaxError('Unexpected token <');
		},
	});
	await expect(api.request('/admin/plugins')).rejects.toThrow('403: Forbidden');
	expect(api.token).toBe('secret-token');
	expect(assignedUrls).toEqual([]);
});

test('openStream redirects to safe reauthUrl on 403 reauthentication_required', async () => {
	globalThis.fetch = async () => ({
		ok: false,
		status: 403,
		statusText: 'Forbidden',
		headers: { get: () => 'application/json' },
		json: async () => ({ code: 'reauthentication_required', error: 'Recent auth required', reauthUrl: '/mfa/reauth' }),
	});

	const api = new ApiClient('secret-token', '/api', false, '', 'https');
	await expect(api.openStream('/admin/stream')).rejects.toThrow('403: Recent auth required');
	expect(api.token).toBe('');
	expect(assignedUrls).toEqual(['https://consumer.example.test/mfa/reauth']);
});

test('uploadDigitalAssetWithProgress redirects on 403 reauthentication_required XHR response', async () => {
	globalThis.XMLHttpRequest = class {
		constructor() {
			this.upload = {};
			this.status = 403;
			this.statusText = 'Forbidden';
			this.responseText = JSON.stringify({
				code: 'reauthentication_required',
				error: 'Recent authentication required.',
				reauthUrl: '/login',
			});
		}
		open() {}
		setRequestHeader() {}
		send() {
			this.onload?.();
		}
	};

	const api = new ApiClient('secret-token', 'https://api.example.test/api', false, 'tenant.example.test', 'https');
	await expect(api.uploadDigitalAssetWithProgress(new FormData())).rejects.toThrow('403: Recent authentication required.');
	expect(api.token).toBe('');
	expect(assignedUrls).toEqual(['https://api.example.test/login?siteHost=tenant.example.test']);
});
