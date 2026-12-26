import { describe, expect, it } from 'bun:test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { createPwaRuntime, type PwaRuntimeConfig } from '../../plugins/iikiti-pwa/assets/sw/pwa-runtime';

function makeConfig(overrides: Partial<PwaRuntimeConfig> = {}): PwaRuntimeConfig {
	return {
		siteId: 7,
		cacheVersion: 1,
		cachePrefix: 'iikiti-pwa-7-v1-abc123',
		precacheCacheName: 'iikiti-pwa-7-v1-abc123-precache',
		runtimeCacheName: 'iikiti-pwa-7-v1-abc123-runtime',
		metaCacheName: 'iikiti-pwa-7-meta',
		offlineUrl: '/_pwa/offline',
		precacheUrls: [],
		rules: [
			{
				pathPattern: '^/build/.*\\.[0-9a-f]{8,16}\\.(js|mjs|css|woff2?|svg|png|jpe?g|webp|avif)$',
				strategy: 'cache_first',
				maxEntries: 50,
				maxAgeSeconds: 86400,
			},
			{
				pathPrefix: '/assets/',
				strategy: 'stale_while_revalidate',
				maxEntries: 100,
				maxAgeSeconds: 86400,
			},
			{
				pathPrefix: '/docs/',
				strategy: 'network_first',
				maxEntries: 2,
				maxAgeSeconds: 3600,
			},
		],
		navigationTimeoutMs: 50,
		requireFunctionalConsent: true,
		consentEnforced: true,
		reservedPrefixes: ['/admin', '/api', '/_pwa', '/_push', '/login', '/logout', '/sw.js', '/manifest.webmanifest'],
		hashedBuildRegex: '^/build/.*\\.[0-9a-f]{8,16}\\.(js|mjs|css|woff2?|svg|png|jpe?g|webp|avif)$',
		...overrides,
	};
}

function makeFakeSw(
	initialCaches: Record<string, Map<string, Response>> = {},
	fetchImpl?: (req: Request | string, init?: RequestInit) => Promise<Response>,
) {
	const store = new Map<string, Map<string, Response>>(Object.entries(initialCaches));
	const deleted: string[] = [];
	const listeners = new Map<string, Array<(ev: unknown) => void>>();

	const caches = {
		async open(name: string) {
			if (!store.has(name)) {
				store.set(name, new Map());
			}
			const bucket = store.get(name)!;
			return {
				async match(req: Request | string) {
					return bucket.get(typeof req === 'string' ? req : req.url);
				},
				async put(req: Request | string, res: Response) {
					bucket.set(typeof req === 'string' ? req : req.url, res);
				},
				async keys() {
					return Array.from(bucket.keys()).map((url) => new Request(url));
				},
				async delete(req: Request | string) {
					return bucket.delete(typeof req === 'string' ? req : req.url);
				},
			};
		},
		async keys() {
			return Array.from(store.keys());
		},
		async delete(name: string) {
			deleted.push(name);
			return store.delete(name);
		},
	};

	const sw = {
		caches,
		location: { origin: 'https://example.test' },
		addEventListener: (type: string, cb: (ev: unknown) => void) => {
			const list = listeners.get(type) ?? [];
			list.push(cb);
			listeners.set(type, list);
		},
		fetch: fetchImpl ?? (async () => basicResponse('ok')),
	} as unknown as ServiceWorkerGlobalScope & { __IIKITI_PWA__?: PwaRuntimeConfig };

	return { sw, store, deleted, listeners };
}

function basicResponse(body: string, headers: Record<string, string> = {}, status = 200): Response {
	const res = new Response(body, { status, headers });
	Object.defineProperty(res, 'type', { value: 'basic' });
	return res;
}

describe('iikiti-pwa SW runtime', () => {
	it('enforces split storability guard for HTML, hashed /build/, and /assets/', () => {
		const { sw } = makeFakeSw();
		const runtime = createPwaRuntime(sw, makeConfig());

		// HTML requires X-Iikiti-Offline: allow (does NOT require public)
		expect(runtime.shouldStoreResponse('/docs/intro', basicResponse('<h1>Hi</h1>', { 'Content-Type': 'text/html', 'X-Iikiti-Offline': 'allow' }), true)).toBe(true);
		expect(runtime.shouldStoreResponse('/docs/intro', basicResponse('<h1>Hi</h1>', { 'Content-Type': 'text/html' }), true)).toBe(false);
		expect(runtime.shouldStoreResponse('/docs/intro', basicResponse('<h1>Hi</h1>', { 'Content-Type': 'text/html', 'X-Iikiti-Offline': 'allow', 'Cache-Control': 'no-store' }), true)).toBe(false);

		// Hashed /build/* allowed; un-hashed /build/importmap.json rejected
		expect(runtime.shouldStoreResponse('/build/app.a1b2c3d4.js', basicResponse('js', { 'Content-Type': 'application/javascript' }), false)).toBe(true);
		expect(runtime.shouldStoreResponse('/build/importmap.json', basicResponse('{}', { 'Content-Type': 'application/json' }), false)).toBe(false);

		// Public DAM asset under /assets/ requires Cache-Control: public and not private
		expect(runtime.shouldStoreResponse('/assets/abc/original', basicResponse('img', { 'Content-Type': 'image/png', 'Cache-Control': 'public, max-age=3600' }), false)).toBe(true);
		expect(runtime.shouldStoreResponse('/assets/abc/original', basicResponse('img', { 'Content-Type': 'image/png', 'Cache-Control': 'private' }), false)).toBe(false);
	});

	it('normalizes case and percent-encoding for reserved prefixes', () => {
		const { sw } = makeFakeSw();
		const runtime = createPwaRuntime(sw, makeConfig());

		expect(runtime.isReserved('/admin')).toBe(true);
		expect(runtime.isReserved('/ADMIN/users')).toBe(true);
		expect(runtime.isReserved('/%61dmin')).toBe(true);
		expect(runtime.isReserved('/_pwa/config')).toBe(true);
		expect(runtime.isReserved('/assets/abc/original')).toBe(false);
		expect(runtime.isReserved('/docs/start')).toBe(false);
	});

	it('purges runtime caches (including per-rule partitions) on purge', async () => {
		const { sw, deleted } = makeFakeSw({
			'iikiti-pwa-7-v1-abc123-runtime-r0': new Map(),
			'iikiti-pwa-7-v1-abc123-runtime-r1': new Map(),
			'iikiti-pwa-7-v1-abc123-precache': new Map(),
			'iikiti-pwa-7-meta': new Map(),
			'other-app-cache': new Map(),
		});
		const runtime = createPwaRuntime(sw, makeConfig());

		await runtime.purgeRuntimeCache();
		expect(deleted).toEqual(['iikiti-pwa-7-v1-abc123-runtime-r0', 'iikiti-pwa-7-v1-abc123-runtime-r1']);
	});

	it('purges precache and runtime caches when consent is revoked, keeping meta', async () => {
		const { sw, deleted } = makeFakeSw({
			'iikiti-pwa-7-v1-abc123-runtime-r0': new Map(),
			'iikiti-pwa-7-v1-abc123-precache': new Map(),
			'iikiti-pwa-7-meta': new Map(),
		});
		const runtime = createPwaRuntime(sw, makeConfig());
		await runtime.setConsentGranted(false);
		expect(deleted).toContain('iikiti-pwa-7-v1-abc123-runtime-r0');
		expect(deleted).toContain('iikiti-pwa-7-v1-abc123-precache');
		expect(deleted).not.toContain('iikiti-pwa-7-meta');
	});

	it('times out stalled preloadResponse and falls back to offline page', async () => {
		const offlineRes = basicResponse('<h1>Offline</h1>', { 'Content-Type': 'text/html' });
		const precache = new Map<string, Response>([['/_pwa/offline', offlineRes]]);
		const { sw, listeners } = makeFakeSw({ 'iikiti-pwa-7-v1-abc123-precache': precache });
		const runtime = createPwaRuntime(sw, makeConfig({ navigationTimeoutMs: 25, requireFunctionalConsent: false }));
		runtime.attach();

		const fetchHandlers = listeners.get('fetch') ?? [];
		expect(fetchHandlers.length).toBe(1);

		let responsePromise: Promise<Response> | undefined;
		const neverResolves = new Promise<Response | undefined>(() => {});
		const navReq = new Request('https://example.test/docs/slow', { method: 'GET' });
		Object.defineProperty(navReq, 'mode', { value: 'navigate' });
		fetchHandlers[0]({
			request: navReq,
			preloadResponse: neverResolves,
			waitUntil: () => {},
			respondWith: (p: Promise<Response>) => {
				responsePromise = p;
			},
		});

		expect(responsePromise).toBeDefined();
		const res = await responsePromise!;
		expect(await res.text()).toContain('Offline');
	});

	it('intercepts /assets/ and stores public DAM responses', async () => {
		const { sw, store, listeners } = makeFakeSw({}, async () =>
			basicResponse('pngbytes', { 'Content-Type': 'image/png', 'Cache-Control': 'public, max-age=3600' }),
		);
		const runtime = createPwaRuntime(sw, makeConfig({ requireFunctionalConsent: false }));
		runtime.attach();

		const fetchHandlers = listeners.get('fetch') ?? [];
		let responsePromise: Promise<Response> | undefined;
		fetchHandlers[0]({
			request: new Request('https://example.test/assets/abc/original', { method: 'GET' }),
			waitUntil: () => {},
			respondWith: (p: Promise<Response>) => {
				responsePromise = p;
			},
		});

		const res = await responsePromise!;
		expect(res.status).toBe(200);
		expect(store.get('iikiti-pwa-7-v1-abc123-runtime-r1')?.size).toBe(1);
	});

	it('built sw-pwa.js parses cleanly as a classic (non-module) script', () => {
		const bundlePath = resolve(import.meta.dir, '../../plugins/iikiti-pwa/public/dist/sw-pwa.js');
		const content = readFileSync(bundlePath, 'utf8');
		expect(content).not.toMatch(/\bexport\s*\{/);
		expect(() => new Function(content)).not.toThrow();
	});
});
