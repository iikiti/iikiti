/* eslint-disable no-restricted-globals */

export interface PwaRouteRule {
	pathPrefix?: string;
	pathPattern?: string;
	strategy: 'network_first' | 'stale_while_revalidate' | 'cache_first';
	maxEntries: number;
	maxAgeSeconds: number;
}

export interface PwaRuntimeConfig {
	siteId: number;
	cacheVersion: number;
	cachePrefix: string;
	precacheCacheName: string;
	runtimeCacheName: string;
	metaCacheName: string;
	offlineUrl: string;
	precacheUrls: string[];
	rules: PwaRouteRule[];
	navigationTimeoutMs: number;
	requireFunctionalConsent: boolean;
	consentEnforced: boolean;
	reservedPrefixes: string[];
	hashedBuildRegex: string;
}

interface CompiledRule {
	rule: PwaRouteRule;
	index: number;
	cacheName: string;
	pattern: RegExp | null;
}

const CONSENT_META_KEY = '/__iikiti_pwa_consent__';
const CACHED_AT_HEADER = 'x-iikiti-sw-cached-at';

export function createPwaRuntime(
	sw: ServiceWorkerGlobalScope & { __IIKITI_PWA__?: PwaRuntimeConfig },
	cfg: PwaRuntimeConfig,
) {
	const hashedBuildRe = new RegExp(cfg.hashedBuildRegex, 'i');
	const reservedLower = cfg.reservedPrefixes.map((p) => p.toLowerCase());
	const compiledRules: CompiledRule[] = cfg.rules.map((rule, index) => {
		let pattern: RegExp | null = null;
		if (rule.pathPattern) {
			try {
				pattern = new RegExp(rule.pathPattern, 'i');
			} catch {
				pattern = null;
			}
		}
		return {
			rule,
			index,
			cacheName: `${cfg.cachePrefix}-runtime-r${index}`,
			pattern,
		};
	});

	const cachePromises = new Map<string, Promise<Cache>>();
	let consentGrantedCache: boolean | null = !cfg.requireFunctionalConsent || !cfg.consentEnforced ? true : null;

	function openCache(name: string): Promise<Cache> {
		const existing = cachePromises.get(name);
		if (existing) {
			return existing;
		}
		const promise = sw.caches.open(name).catch((err) => {
			cachePromises.delete(name);
			throw err;
		});
		cachePromises.set(name, promise);
		return promise;
	}

	function normalizeForReserveCheck(pathname: string): string {
		try {
			return decodeURIComponent(pathname).toLowerCase();
		} catch {
			return pathname.toLowerCase();
		}
	}

	function isReserved(pathname: string): boolean {
		const normalized = normalizeForReserveCheck(pathname);
		for (const prefix of reservedLower) {
			if (normalized === prefix || normalized.startsWith(prefix + '/')) {
				return true;
			}
		}
		return false;
	}

	function matchRule(pathname: string): CompiledRule | null {
		for (const compiled of compiledRules) {
			if (compiled.pattern && compiled.pattern.test(pathname)) {
				return compiled;
			}
			if (compiled.rule.pathPrefix && pathname.startsWith(compiled.rule.pathPrefix)) {
				return compiled;
			}
		}
		return null;
	}

	async function isConsentGranted(): Promise<boolean> {
		if (!cfg.requireFunctionalConsent || !cfg.consentEnforced) {
			return true;
		}
		if (consentGrantedCache !== null) {
			return consentGrantedCache;
		}
		try {
			const meta = await openCache(cfg.metaCacheName);
			const res = await meta.match(CONSENT_META_KEY);
			if (!res) {
				consentGrantedCache = false;
				return false;
			}
			const json = (await res.json()) as { granted?: boolean };
			consentGrantedCache = json?.granted === true;
			return consentGrantedCache;
		} catch {
			return false;
		}
	}

	async function setConsentGranted(granted: boolean): Promise<void> {
		consentGrantedCache = granted;
		try {
			const meta = await openCache(cfg.metaCacheName);
			await meta.put(
				CONSENT_META_KEY,
				new Response(JSON.stringify({ granted }), {
					headers: { 'Content-Type': 'application/json' },
				}),
			);
			if (!granted) {
				await purgeAllPwaCaches();
			} else if (cfg.precacheUrls.length > 0 || cfg.offlineUrl) {
				await precache();
			}
		} catch {
			// best effort
		}
	}

	async function purgeRuntimeCache(): Promise<void> {
		try {
			const names = await sw.caches.keys();
			await Promise.all(
				names
					.filter((name) => name.startsWith('iikiti-pwa-') && name.includes('-runtime'))
					.map((name) => {
						cachePromises.delete(name);
						return sw.caches.delete(name);
					}),
			);
		} catch {
			// best effort
		}
	}

	async function purgeAllPwaCaches(): Promise<void> {
		try {
			const names = await sw.caches.keys();
			await Promise.all(
				names
					.filter((name) => name.startsWith('iikiti-pwa-') && !name.endsWith('-meta'))
					.map((name) => {
						cachePromises.delete(name);
						return sw.caches.delete(name);
					}),
			);
		} catch {
			// best effort
		}
	}

	function shouldStoreResponse(pathname: string, response: Response, isNavigation: boolean): boolean {
		if (!response || response.status !== 200 || response.type !== 'basic') {
			return false;
		}
		const cacheControl = (response.headers.get('Cache-Control') || '').toLowerCase();
		if (cacheControl.includes('no-store')) {
			return false;
		}
		const contentType = (response.headers.get('Content-Type') || '').toLowerCase();
		if (isNavigation || contentType.includes('text/html')) {
			// Navigations/HTML: require explicit anonymous/live marker; do NOT require `public`.
			return response.headers.get('X-Iikiti-Offline') === 'allow';
		}
		// Static assets: content-hashed /build/ file OR public DAM delivery URL (`/assets/`) with `public`.
		if (hashedBuildRe.test(pathname)) {
			return true;
		}
		if (
			pathname.startsWith('/assets/') &&
			cacheControl.includes('public') &&
			!cacheControl.includes('private')
		) {
			return true;
		}
		return false;
	}

	async function stampAndPut(cacheName: string, request: Request, response: Response, maxEntries: number): Promise<void> {
		try {
			const headers = new Headers(response.headers);
			headers.set(CACHED_AT_HEADER, String(Date.now()));
			const clone = response.clone();
			const stamped = new Response(clone.body, {
				status: response.status,
				statusText: response.statusText,
				headers,
			});
			const cache = await openCache(cacheName);
			await cache.put(request, stamped);

			if (maxEntries > 0) {
				const keys = await cache.keys();
				const excess = keys.length - maxEntries;
				if (excess > 0) {
					await Promise.all(keys.slice(0, excess).map((key) => cache.delete(key)));
				}
			}
		} catch (err) {
			if (err && typeof err === 'object' && 'name' in err && (err as { name: string }).name === 'QuotaExceededError') {
				await purgeRuntimeCache();
			}
		}
	}

	function isExpired(response: Response, maxAgeSeconds: number): boolean {
		if (maxAgeSeconds <= 0) {
			return false;
		}
		const cachedAtRaw = response.headers.get(CACHED_AT_HEADER);
		if (!cachedAtRaw) {
			return false;
		}
		const cachedAt = Number(cachedAtRaw);
		if (!Number.isFinite(cachedAt)) {
			return false;
		}
		return Date.now() - cachedAt > maxAgeSeconds * 1000;
	}

	async function precache(): Promise<void> {
		if (!(await isConsentGranted())) {
			return;
		}
		const urls = Array.from(new Set([cfg.offlineUrl, ...cfg.precacheUrls].filter(Boolean)));
		if (urls.length === 0) {
			return;
		}
		try {
			const cache = await openCache(cfg.precacheCacheName);
			for (const url of urls) {
				try {
					const req = new Request(url, { credentials: 'omit' });
					const res = await sw.fetch(req);
					if (res.headers.get('X-Iikiti-Offline') === 'purge') {
						await purgeRuntimeCache();
						continue;
					}
					const pathname = new URL(url, sw.location.origin).pathname;
					const isNavigation = url === cfg.offlineUrl;
					if (shouldStoreResponse(pathname, res, isNavigation)) {
						await cache.put(req, res);
					}
				} catch {
					// skip failing precache entries so install does not fail
				}
			}
		} catch {
			// best effort
		}
	}

	async function resolvePreloadWithTimeout(
		preloadResponse: Promise<Response | undefined>,
		timeoutMs: number,
	): Promise<Response | undefined> {
		let timer: ReturnType<typeof setTimeout> | undefined;
		try {
			return await Promise.race([
				preloadResponse,
				new Promise<never>((_, reject) => {
					timer = setTimeout(() => reject(new Error('preload_timeout')), timeoutMs);
				}),
			]);
		} finally {
			if (timer !== undefined) {
				clearTimeout(timer);
			}
		}
	}

	async function fetchWithTimeout(
		request: Request,
		timeoutMs: number,
		preloadResponse?: Promise<Response | undefined>,
	): Promise<Response> {
		if (preloadResponse) {
			const preloaded = await resolvePreloadWithTimeout(preloadResponse, timeoutMs);
			if (preloaded) {
				return preloaded;
			}
		}
		const controller = new AbortController();
		const timer = setTimeout(() => controller.abort(), timeoutMs);
		try {
			return await sw.fetch(request, { signal: controller.signal });
		} finally {
			clearTimeout(timer);
		}
	}

	async function handleFetch(event: FetchEvent, compiled: CompiledRule, isNavigation: boolean): Promise<Response> {
		const request = event.request;
		const rule = compiled.rule;
		const pathname = new URL(request.url).pathname;
		const consentOk = await isConsentGranted();
		const preload =
			isNavigation && 'preloadResponse' in event
				? (event as FetchEvent & { preloadResponse?: Promise<Response | undefined> }).preloadResponse
				: undefined;

		const inspectAndMaybeStore = async (response: Response): Promise<Response> => {
			// Check purge on EVERY intercepted response BEFORE the storability guard.
			if (response.headers.get('X-Iikiti-Offline') === 'purge') {
				await purgeRuntimeCache();
				return response;
			}
			if (consentOk && shouldStoreResponse(pathname, response, isNavigation)) {
				await stampAndPut(compiled.cacheName, request, response, rule.maxEntries);
			}
			return response;
		};

		if (rule.strategy === 'cache_first') {
			let cached: Response | undefined;
			if (consentOk) {
				const cache = await openCache(compiled.cacheName);
				cached = await cache.match(request);
				if (cached && !isExpired(cached, rule.maxAgeSeconds)) {
					return cached;
				}
			}
			try {
				const network = await sw.fetch(request);
				return await inspectAndMaybeStore(network);
			} catch {
				if (cached) {
					return cached;
				}
				return new Response('Offline', { status: 503 });
			}
		}

		if (rule.strategy === 'stale_while_revalidate') {
			const cached = consentOk ? await (await openCache(compiled.cacheName)).match(request) : undefined;
			const networkPromise = (async () => {
				try {
					const preloaded = preload ? await resolvePreloadWithTimeout(preload, cfg.navigationTimeoutMs) : undefined;
					const res = preloaded ?? (await sw.fetch(request));
					return await inspectAndMaybeStore(res);
				} catch {
					return null;
				}
			})();
			if (cached && !isExpired(cached, rule.maxAgeSeconds)) {
				event.waitUntil(networkPromise);
				return cached;
			}
			const network = await networkPromise;
			if (network) {
				return network;
			}
			if (cached) {
				return cached;
			}
			if (isNavigation) {
				return offlineFallback();
			}
			return new Response('Offline', { status: 503 });
		}

		// network_first (default for navigations)
		try {
			const network = await fetchWithTimeout(request, cfg.navigationTimeoutMs, preload);
			return await inspectAndMaybeStore(network);
		} catch {
			if (consentOk) {
				const cache = await openCache(compiled.cacheName);
				const cached = await cache.match(request);
				if (cached) {
					return cached;
				}
			}
			const precacheStore = await openCache(cfg.precacheCacheName);
			const precached = await precacheStore.match(request);
			if (precached) {
				return precached;
			}
			if (isNavigation) {
				return offlineFallback();
			}
			return new Response('Offline', { status: 503 });
		}
	}

	async function offlineFallback(): Promise<Response> {
		try {
			const precacheStore = await openCache(cfg.precacheCacheName);
			const cached = await precacheStore.match(cfg.offlineUrl);
			if (cached) {
				return cached;
			}
		} catch {
			// fall through
		}
		return new Response('<!doctype html><title>Offline</title><h1>You are offline</h1><p>Check your connection and try again.</p>', {
			status: 503,
			headers: { 'Content-Type': 'text/html; charset=utf-8' },
		});
	}

	function attach(): void {
		sw.addEventListener('activate', (event) => {
			event.waitUntil(precache());
		});

		sw.addEventListener('message', (event) => {
			const data = event.data as { type?: string; granted?: boolean } | null;
			if (!data || typeof data.type !== 'string') {
				return;
			}
			if (data.type === 'iikiti-pwa:consent') {
				const source = event.source as { frameType?: string } | null;
				if (!source || source.frameType !== 'top-level') {
					return;
				}
				event.waitUntil(setConsentGranted(data.granted === true));
			} else if (data.type === 'iikiti-pwa:purge') {
				event.waitUntil(purgeRuntimeCache());
			}
		});

		sw.addEventListener('fetch', (event) => {
			const request = event.request;
			if (request.method !== 'GET' || request.headers.has('Range')) {
				return;
			}
			let url: URL;
			try {
				url = new URL(request.url);
			} catch {
				return;
			}
			if (url.origin !== sw.location.origin) {
				return;
			}
			if (isReserved(url.pathname)) {
				return;
			}
			const isNavigation = request.mode === 'navigate';
			const compiled = matchRule(url.pathname);
			if (!compiled) {
				return;
			}
			event.respondWith(handleFetch(event, compiled, isNavigation));
		});
	}

	return {
		attach,
		shouldStoreResponse,
		isReserved,
		matchRule: (pathname: string) => matchRule(pathname)?.rule ?? null,
		purgeRuntimeCache,
		purgeAllPwaCaches,
		setConsentGranted,
	};
}
