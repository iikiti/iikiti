/**
 * iikiti Consent Management Platform (v2) client runtime.
 */
import { installGppApi } from './standards/gpp/gpp-api';
import { installTcfShim } from './standards/gpp/tcf-shim';
import { installUspShim } from './standards/gpp/usp-shim';
import { buildConsentModePayload, pushConsentModeUpdate } from './standards/gpp/consent-mode';
import { startRuntimeLeakMonitor } from './consent-leak-monitor';

(function () {
	if (typeof window === 'undefined' || typeof document === 'undefined' || typeof document.getElementById !== 'function') {
		return;
	}
	if (window.iikiti?.consent) {
		return;
	}

	const consent = createConsentManager({}, {
		fetch: (...args) => window.fetch(...args),
		localStorage: window.localStorage,
		sessionStorage: window.sessionStorage,
		dispatchEvent: (evt) => window.dispatchEvent(evt),
		document,
		window,
		readConfig: () => {
			try {
				const el = document.getElementById('iikiti-consent-config');
				return el ? JSON.parse(el.textContent || '{}') : {};
			} catch {
				return {};
			}
		},
	});

	window.iikiti = window.iikiti || {};
	window.iikiti.consent = consent;

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => consent.initialize());
	} else {
		consent.initialize();
	}
})();

export function createConsentManager(config, deps = {}) {
	const {
		fetch: fetchFn = globalThis.fetch?.bind(globalThis),
		localStorage: ls = globalThis.localStorage,
		sessionStorage: ss = globalThis.sessionStorage,
		dispatchEvent: dispatch = globalThis.dispatchEvent?.bind(globalThis),
		document: doc = globalThis.document,
		window: win = globalThis.window ?? {},
		readConfig,
	} = deps;

	const STORAGE_KEY = 'iikiti:consent:v2';
	let state = {
		ready: false,
		hasConsented: false,
		stale: true,
		policyVersion: 0,
		configVersion: Number(config.version ?? 1),
		categories: { necessary: true, functional: false, analytics: false, marketing: false, embedded_media: false },
		services: {},
		vendors: {},
		legalFramework: 'default',
		gppString: '',
		tcString: '',
		uspString: '1---',
		proofToken: null,
		signals: {},
		banner: {},
		servicesCatalog: [],
	};
	let listeners = [];
	let initialized = false;
	let initPromise = null;
	let stateEpoch = 0;
	let pendingBannerMode = null;
	let stopLeakMonitor = null;

	const gppRuntime = installGppApi(win);
	const tcfShim = installTcfShim(win);
	const uspShim = installUspShim(win);

	function isAllowed(category, serviceKey = null) {
		if (category === 'necessary') return true;
		if (!state.ready || !state.hasConsented || state.stale) return false;
		if (serviceKey && Object.prototype.hasOwnProperty.call(state.services, serviceKey)) {
			return state.services[serviceKey] === true;
		}
		return state.categories?.[category] === true;
	}

	function persistNonSensitiveLocal() {
		try {
			ls?.setItem?.(
				STORAGE_KEY,
				JSON.stringify({
					hasConsented: state.hasConsented,
					policyVersion: state.policyVersion,
					categories: state.categories,
					services: state.services,
					legalFramework: state.legalFramework,
				})
			);
		} catch {
			// ignore
		}
	}

	function emitChange() {
		const snapshot = { ...state };
		for (const fn of listeners) {
			try {
				fn(snapshot);
			} catch {
				// isolate listener errors
			}
		}
	}

	function syncStandards() {
		const gpcActive = Boolean(state.signals?.gpc || win.navigator?.globalPrivacyControl === true);
		const cm = buildConsentModePayload(state.categories || {}, state.ready && state.hasConsented && !state.stale, gpcActive);
		pushConsentModeUpdate(win, cm);
		try {
			dispatch?.(new CustomEvent('iikiti:consent-mode-update', { detail: { ...cm, consent_state: { ...state } } }));
		} catch {
			// ignore
		}
		gppRuntime.update({
			gppString: state.gppString || '',
			signalStatus: state.ready ? 'ready' : 'not ready',
		});
		if (state.tcString) {
			tcfShim.update({
				tcString: state.tcString,
				gdprApplies: ['gdpr', 'uk_gdpr', 'fadp'].includes(state.legalFramework),
				eventStatus: state.hasConsented ? 'useractioncomplete' : 'tcloaded',
			});
		}
		if (state.uspString) {
			uspShim.update(state.uspString);
		}
	}

	function releaseBlockedScripts() {
		if (!doc?.querySelectorAll) return;
		doc.querySelectorAll('script[data-consent-blocked="1"]').forEach((el) => {
			const category = el.dataset.consentCategory;
			const serviceKey = el.dataset.consentService || null;
			if (!isAllowed(category, serviceKey)) return;

			const replacement = doc.createElement('script');
			if (el.dataset.consentType) replacement.type = el.dataset.consentType;
			if (el.dataset.consentSrc) {
				replacement.src = el.dataset.consentSrc;
			} else {
				replacement.textContent = el.textContent ?? '';
			}
			el.parentNode?.replaceChild(replacement, el);
		});
	}

	function releaseAllowedEmbeds() {
		if (!doc?.querySelectorAll) return;
		doc.querySelectorAll('[data-consent-embed="1"]').forEach((placeholder) => {
			const category = placeholder.dataset.consentCategory || 'embedded_media';
			const serviceKey = placeholder.dataset.consentService || null;
			if (isAllowed(category, serviceKey)) {
				hydratePlaceholder(placeholder);
			}
		});
	}

	function hydratePlaceholder(placeholder) {
		if (!placeholder?.parentNode) return;
		const payloadScript = placeholder.querySelector?.('script[data-consent-embed-template="1"]');
		if (payloadScript) {
			try {
				const rawHtml = JSON.parse(payloadScript.textContent || '""');
				if (typeof rawHtml === 'string' && rawHtml !== '') {
					const tpl = doc.createElement('template');
					tpl.innerHTML = rawHtml;
					placeholder.parentNode.replaceChild(tpl.content.cloneNode(true), placeholder);
					return;
				}
			} catch {
				return;
			}
		}
		const legacyTpl = placeholder.querySelector?.('template[data-consent-embed-template="1"]');
		if (legacyTpl?.content) {
			placeholder.parentNode.replaceChild(legacyTpl.content.cloneNode(true), placeholder);
		}
	}

	function bindEmbedPlaceholderClicks() {
		if (!doc?.addEventListener) return;
		doc.addEventListener('click', (evt) => {
			const btn = evt.target?.closest?.('[data-consent-action]');
			if (!btn) return;
			const action = btn.dataset.consentAction;
			const placeholder = btn.closest('[data-consent-embed="1"]');
			if (!placeholder) return;
			const serviceKey = placeholder.dataset.consentService;
			if (action === 'unlock-once') {
				hydratePlaceholder(placeholder);
			} else if (action === 'unlock-always' && serviceKey) {
				void setConsent({ services: { ...state.services, [serviceKey]: true } });
			}
		});

		doc.addEventListener('click', (evt) => {
			const trigger = evt.target?.closest?.('[data-iikiti-consent-open]');
			if (trigger) {
				evt.preventDefault();
				showPreferences();
			}
		});
	}

	function matchesPattern(name, pattern) {
		if (!pattern) return false;
		if (pattern.endsWith('*')) {
			return name.startsWith(pattern.slice(0, -1));
		}
		return name === pattern;
	}

	function expireCookieEverywhere(name) {
		if (!doc) return;
		doc.cookie = `${name}=; Max-Age=0; path=/`;
		const host = win.location?.hostname || '';
		if (host && host.includes('.')) {
			const parts = host.split('.');
			for (let i = 0; i <= parts.length - 2; i++) {
				const domain = '.' + parts.slice(i).join('.');
				doc.cookie = `${name}=; Max-Age=0; path=/; domain=${domain}`;
			}
		}
	}

	function purgeRevokedStorage(prevCategories, nextCategories) {
		const revoked = Object.keys(prevCategories || {}).filter(
			(cat) => cat !== 'necessary' && prevCategories[cat] === true && nextCategories[cat] !== true
		);
		if (revoked.length === 0) return;

		const activeCookieNames = (doc?.cookie || '')
			.split(';')
			.map((c) => c.trim().split('=')[0])
			.filter(Boolean);

		for (const svc of state.servicesCatalog || []) {
			if (!revoked.includes(svc.category)) continue;
			for (const cookieDef of svc.cookies || []) {
				const pat = cookieDef.namePattern;
				for (const activeName of activeCookieNames) {
					if (matchesPattern(activeName, pat)) {
						expireCookieEverywhere(activeName);
					}
				}
				if (pat && !pat.endsWith('*')) {
					expireCookieEverywhere(pat);
				}
			}
			for (const key of svc.storageKeys || []) {
				const prefix = key.replace(/\*$/, '');
				try {
					for (let i = (ls?.length ?? 0) - 1; i >= 0; i--) {
						const k = ls.key(i);
						if (k && k.startsWith(prefix)) ls.removeItem(k);
					}
					for (let i = (ss?.length ?? 0) - 1; i >= 0; i--) {
						const k = ss.key(i);
						if (k && k.startsWith(prefix)) ss.removeItem(k);
					}
				} catch {
					// ignore storage access errors
				}
			}
		}

		try {
			dispatch?.(new CustomEvent('iikiti:consent-revoked', { detail: { revokedCategories: revoked } }));
		} catch {
			// ignore
		}
	}

	async function redeemSyncTokenIfPresent() {
		try {
			const url = new URL(win.location?.href || '');
			let token = null;
			// Prefer URL fragment (#iikiti_cs=) so tokens never hit server logs/Referer.
			if (url.hash && url.hash.includes('iikiti_cs=')) {
				const hashParams = new URLSearchParams(url.hash.slice(1));
				token = hashParams.get('iikiti_cs');
				hashParams.delete('iikiti_cs');
				url.hash = hashParams.toString() ? `#${hashParams.toString()}` : '';
			} else if (url.searchParams.has('iikiti_cs')) {
				token = url.searchParams.get('iikiti_cs');
				url.searchParams.delete('iikiti_cs');
			}
			if (!token) return;
			win.history?.replaceState?.({}, '', url.toString());

			await fetchFn(config.syncRedeemUrl || '/_privacy/sync-redeem', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				credentials: 'include',
				body: JSON.stringify({ token }),
			});
		} catch {
			// ignore
		}
	}

	function applyServerState(data, prevCategories) {
		state = {
			...state,
			ready: true,
			hasConsented: true,
			stale: false,
			categories: data.categories || state.categories,
			services: data.services || state.services,
			vendors: data.vendors || state.vendors,
			legalFramework: data.legalFramework || state.legalFramework,
			policyVersion: data.policyVersion ?? state.policyVersion,
			gppString: data.gppString || '',
			tcString: data.tcString || '',
			uspString: data.uspString || '1---',
			proofToken: data.proofToken || null,
		};
		persistNonSensitiveLocal();
		purgeRevokedStorage(prevCategories, state.categories);
		syncStandards();
		releaseBlockedScripts();
		releaseAllowedEmbeds();
		hideBanner();
		emitChange();
	}

	async function setConsent(payload) {
		const myEpoch = ++stateEpoch;
		const prevCategories = { ...state.categories };
		const nextCategories = {
			...state.categories,
			...(payload.categories || {}),
			necessary: true,
		};
		const nextServices = { ...state.services, ...(payload.services || {}) };
		const nextVendors = { ...state.vendors, ...(payload.vendors || {}) };

		try {
			const res = await fetchFn(config.consentUrl || '/_privacy/consent', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				credentials: 'include',
				body: JSON.stringify({
					categories: nextCategories,
					services: nextServices,
					vendors: nextVendors,
					overrideGpc: Boolean(payload.overrideGpc),
				}),
			});
			if (!res.ok || myEpoch !== stateEpoch) {
				// Fail closed: do not unlock trackers without server proof receipt.
				return { ...state };
			}
			const data = await res.json();
			applyServerState(data, prevCategories);
		} catch {
			// Fail closed on network failure.
			return { ...state };
		}

		return { ...state };
	}

	function acceptAll() {
		return setConsent({
			categories: { necessary: true, functional: true, analytics: true, marketing: true, embedded_media: true },
		});
	}

	function rejectAll() {
		return setConsent({
			categories: { necessary: true, functional: false, analytics: false, marketing: false, embedded_media: false },
			services: {},
			vendors: {},
		});
	}

	async function withdraw() {
		const myEpoch = ++stateEpoch;
		const prevCategories = { ...state.categories };
		try {
			const res = await fetchFn(config.consentUrl || '/_privacy/consent', {
				method: 'DELETE',
				credentials: 'include',
			});
			if (res.ok && myEpoch === stateEpoch) {
				const data = await res.json();
				applyServerState(data, prevCategories);
				return { ...state };
			}
		} catch {
			// ignore
		}
		return { ...state };
	}

	function mountBanner(mode) {
		const container = doc?.getElementById?.('iikiti-consent-banner');
		if (!container) return;
		container.hidden = false;
		if (win.iikiti?.consentBanner?.mount) {
			pendingBannerMode = null;
			win.iikiti.consentBanner.mount(container, api, mode);
		} else {
			pendingBannerMode = mode;
		}
	}

	function showBanner() {
		mountBanner('banner');
	}

	function showPreferences() {
		mountBanner('preferences');
	}

	function hideBanner() {
		pendingBannerMode = null;
		const container = doc?.getElementById?.('iikiti-consent-banner');
		if (container) container.hidden = true;
	}

	function flushPendingBanner() {
		if (pendingBannerMode) {
			mountBanner(pendingBannerMode);
		}
	}

	async function createSyncUrl(targetOrigin, targetSiteId) {
		const res = await fetchFn(config.syncTokenUrl || '/_privacy/sync-token', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			credentials: 'include',
			body: JSON.stringify({ targetSiteId }),
		});
		if (!res.ok) return targetOrigin;
		const { token } = await res.json();
		const u = new URL(targetOrigin);
		u.hash = `iikiti_cs=${encodeURIComponent(token)}`;
		return u.toString();
	}

	function initialize() {
		if (initialized) return Promise.resolve({ ...state });
		if (initPromise) return initPromise;

		const startEpoch = stateEpoch;
		initPromise = (async () => {
			if (readConfig) {
				config = { ...config, ...readConfig() };
			}
			bindEmbedPlaceholderClicks();
			await redeemSyncTokenIfPresent();

			try {
				const res = await fetchFn(config.bootstrapUrl || '/_privacy/bootstrap', {
					headers: { Accept: 'application/json' },
					credentials: 'include',
				});
				if (res.ok && startEpoch === stateEpoch) {
					const boot = await res.json();
					state = {
						...state,
						...(boot.state || {}),
						ready: true,
						banner: boot.banner || {},
						servicesCatalog: boot.services || [],
						legalFramework: boot.legalFramework?.id || boot.state?.legalFramework || 'default',
					};
					if (boot.leakMonitor?.enabled && boot.leakMonitor?.token && !stopLeakMonitor) {
						stopLeakMonitor = startRuntimeLeakMonitor(api, {
							token: boot.leakMonitor.token,
							sampleRate: 1.0, // already sampled server-side
							reportUrl: config.leakReportUrl || '/_privacy/leak-report',
							fetchFn,
						});
					}
				}
			} catch {
				// fail closed; keep non-consented defaults
			}

			initialized = true;
			state.ready = true;
			syncStandards();
			releaseBlockedScripts();
			releaseAllowedEmbeds();
			if (!state.hasConsented || state.stale) {
				showBanner();
			} else {
				hideBanner();
			}
			emitChange();
			try {
				dispatch?.(new CustomEvent('iikiti:consent-ready', { detail: { state: { ...state } } }));
			} catch {
				// ignore
			}
			return { ...state };
		})().finally(() => {
			initPromise = null;
		});

		return initPromise;
	}

	const api = {
		ready: () => initialize(),
		getState: () => ({ ...state }),
		isAllowed,
		acceptAll,
		rejectAll,
		setConsent,
		withdraw,
		allow: (cat) => setConsent({ categories: { [cat]: true } }),
		deny: (cat) => setConsent({ categories: { [cat]: false } }),
		onChange(fn) {
			listeners.push(fn);
			return () => {
				listeners = listeners.filter((l) => l !== fn);
			};
		},
		showBanner,
		showPreferences,
		hideBanner,
		flushPendingBanner,
		unlockEmbed: (elOrServiceKey, remember = false) => {
			if (typeof elOrServiceKey === 'string') {
				if (remember) {
					return setConsent({ services: { [elOrServiceKey]: true } });
				}
				const escaped = typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
					? CSS.escape(elOrServiceKey)
					: elOrServiceKey.replace(/[^a-zA-Z0-9_-]/g, '');
				doc?.querySelectorAll?.(`[data-consent-embed="1"][data-consent-service="${escaped}"]`).forEach(hydratePlaceholder);
				return Promise.resolve({ ...state });
			}
			hydratePlaceholder(elOrServiceKey);
			return Promise.resolve({ ...state });
		},
		createSyncUrl,
		getGppString: () => state.gppString || '',
		getTcString: () => state.tcString || '',
		getUspString: () => state.uspString || '1---',
		getConfig: () => ({ ...config }),
		initialize,
	};

	return api;
}
