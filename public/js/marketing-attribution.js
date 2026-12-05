(function () {
	'use strict';

	const STORAGE_KEY = 'iikiti_attribution_v1';
	const configEl = document.getElementById('iikiti-attribution-config');
	let cfg = { enabled: true, ttlDays: 30, model: 'first_touch', requireConsent: true, consentCategory: 'marketing', params: ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid', 'li_fat_id', 'twclid', 'epik', 'yclid', 'mc_cid', 'mc_eid', 'ref'] };
	if (configEl && configEl.type === 'application/json') {
		try {
			cfg = Object.assign(cfg, JSON.parse(configEl.textContent || '{}'));
		} catch {
			// Use defaults.
		}
	}

	function isConsentAllowed() {
		if (!cfg.requireConsent) return true;
		const consent = window.iikiti && window.iikiti.consent;
		if (!consent) return !document.getElementById('iikiti-consent-config');
		const state = typeof consent.getState === 'function' ? consent.getState() : null;
		if (!state || !state.ready || state.stale) return false;
		return typeof consent.isAllowed === 'function' && consent.isAllowed(cfg.consentCategory || 'marketing') === true;
	}

	function readStored() {
		try {
			const raw = localStorage.getItem(STORAGE_KEY);
			if (!raw) return null;
			const parsed = JSON.parse(raw);
			if (!parsed || typeof parsed.expiresAt !== 'number' || Date.now() > parsed.expiresAt) {
				localStorage.removeItem(STORAGE_KEY);
				return null;
			}
			return parsed;
		} catch {
			return null;
		}
	}

	function capture() {
		if (!cfg.enabled) return;
		if (!isConsentAllowed()) {
			try { localStorage.removeItem(STORAGE_KEY); } catch {}
			return;
		}
		const existing = readStored();
		if (existing && cfg.model === 'first_touch') return;

		const urlParams = new URLSearchParams(window.location.search);
		const captured = {};
		let hasParam = false;
		for (const key of cfg.params || []) {
			const val = urlParams.get(key);
			if (val !== null && val.trim() !== '') {
				captured[key] = val.trim().slice(0, 512);
				hasParam = true;
			}
		}
		if (!hasParam && existing) return;

		const now = Date.now();
		const record = {
			params: captured,
			landingPageUrl: window.location.href.slice(0, 2048),
			landingReferrer: (document.referrer || '').slice(0, 2048),
			capturedAt: new Date(now).toISOString(),
			expiresAt: now + Math.max(1, Number(cfg.ttlDays || 30)) * 86400 * 1000,
		};
		try {
			localStorage.setItem(STORAGE_KEY, JSON.stringify(record));
		} catch {
			// Ignore quota errors.
		}
	}

	window.iikiti = window.iikiti || {};
	window.iikiti.attribution = {
		get: function () {
			return isConsentAllowed() ? readStored() : null;
		},
		clear: function () {
			try { localStorage.removeItem(STORAGE_KEY); } catch {}
		},
	};

	let consentSubscribed = false;
	function subscribeConsent() {
		if (!consentSubscribed && window.iikiti.consent && typeof window.iikiti.consent.onChange === 'function') {
			consentSubscribed = true;
			window.iikiti.consent.onChange(capture);
		}
	}

	capture();
	subscribeConsent();
	window.addEventListener('iikiti:consent-ready', function () {
		subscribeConsent();
		capture();
	});
})();
