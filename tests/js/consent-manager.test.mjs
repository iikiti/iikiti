import { describe, expect, test } from 'bun:test';
import { createConsentManager } from '../../plugins/consent-management/assets/consent-manager.js';
import { startRuntimeLeakMonitor } from '../../plugins/consent-management/assets/consent-leak-monitor.js';

function makeMockDeps(fetchImpl) {
	const store = new Map();
	const cookies = [];
	const doc = {
		getElementById: () => null,
		querySelectorAll: () => [],
		addEventListener: () => {},
		createElement: (tag) => ({ tagName: tag.toUpperCase(), innerHTML: '', content: { cloneNode: () => ({}) } }),
		get cookie() {
			return cookies.join('; ');
		},
		set cookie(val) {
			cookies.push(val);
		},
	};
	return {
		cookies,
		deps: {
			fetch: fetchImpl,
			localStorage: {
				getItem: (k) => store.get(k) ?? null,
				setItem: (k, v) => store.set(k, v),
				removeItem: (k) => store.delete(k),
				get length() {
					return store.size;
				},
				key: (i) => Array.from(store.keys())[i] ?? null,
			},
			sessionStorage: { length: 0, key: () => null, removeItem: () => {} },
			dispatchEvent: () => {},
			document: doc,
			window: { location: { href: 'https://example.com/#iikiti_cs=tok123', hostname: 'example.com' }, history: { replaceState: () => {} } },
		},
	};
}

describe('Consent Management v2 runtime', () => {
	test('fails closed before consent and unlocks after server-confirmed acceptAll()', async () => {
		const calls = [];
		const { deps } = makeMockDeps(async (url, init) => {
			calls.push({ url, method: init?.method || 'GET' });
			if (url.includes('sync-redeem')) return { ok: true, json: async () => ({ redeemed: true }) };
			if (url.includes('bootstrap')) {
				return { ok: true, json: async () => ({ state: { hasConsented: false, stale: true }, services: [] }) };
			}
			return {
				ok: true,
				json: async () => ({
					proofToken: 'proof-1',
					categories: { necessary: true, functional: true, analytics: true, marketing: true, embedded_media: true },
					services: {},
					vendors: {},
					legalFramework: 'gdpr',
					policyVersion: 1,
					gppString: 'DBABM~test',
					uspString: '1---',
				}),
			};
		});

		const mgr = createConsentManager({ version: 1 }, deps);
		expect(mgr.isAllowed('necessary')).toBe(true);
		expect(mgr.isAllowed('analytics')).toBe(false);

		await mgr.initialize();
		expect(calls.some((c) => c.url.includes('sync-redeem'))).toBe(true);
		expect(mgr.isAllowed('analytics')).toBe(false);

		await mgr.acceptAll();
		expect(mgr.isAllowed('analytics')).toBe(true);
		expect(mgr.getGppString()).toBe('DBABM~test');
	});

	test('withdraw() sends a single DELETE request without double-writing POST', async () => {
		const methods = [];
		const { deps } = makeMockDeps(async (url, init) => {
			methods.push(init?.method || 'GET');
			return {
				ok: true,
				json: async () => ({
					proofToken: 'proof-w',
					categories: { necessary: true, functional: false, analytics: false, marketing: false, embedded_media: false },
					services: {},
					vendors: {},
					legalFramework: 'gdpr',
					policyVersion: 1,
				}),
			};
		});

		const mgr = createConsentManager({ version: 1 }, deps);
		await mgr.withdraw();
		expect(methods).toEqual(['DELETE']);
		expect(mgr.isAllowed('marketing')).toBe(false);
	});

	test('fails closed on server error in setConsent()', async () => {
		const { deps } = makeMockDeps(async () => ({ ok: false, status: 500, json: async () => ({}) }));
		const mgr = createConsentManager({ version: 1 }, deps);
		await mgr.acceptAll();
		expect(mgr.isAllowed('analytics')).toBe(false);
	});

	test('startRuntimeLeakMonitor returns cleanup function cleanly', () => {
		const stop = startRuntimeLeakMonitor({ getState: () => ({ hasConsented: false }) }, { token: 't1', sampleRate: 1.0 });
		expect(typeof stop).toBe('function');
		stop();
	});
});
