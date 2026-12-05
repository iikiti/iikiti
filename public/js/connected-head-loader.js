(function () {
	'use strict';

	const configEl = document.getElementById('iikiti-connected-head-tags');
	if (!configEl || configEl.type !== 'application/json') {
		return;
	}

	let parsed;
	try {
		parsed = JSON.parse(configEl.textContent || '{}');
	} catch {
		return;
	}

	const tags = Array.isArray(parsed.tags) ? parsed.tags : [];
	if (tags.length === 0) {
		return;
	}

	window.__iikitiLoadedTags = window.__iikitiLoadedTags || {};

	function isAllowed(tag) {
		if (!tag.requireConsent) {
			return true;
		}
		const consent = window.iikiti && window.iikiti.consent;
		if (!consent) {
			// If Consent Management is not active on the site, allow; if it is present, fail closed until ready.
			return !document.getElementById('iikiti-consent-config');
		}
		const state = typeof consent.getState === 'function' ? consent.getState() : null;
		if (!state || !state.ready || state.stale) {
			return false;
		}
		return typeof consent.isAllowed === 'function' && consent.isAllowed(tag.consentCategory || 'analytics') === true;
	}

	function loadTag(tag) {
		const dedupKey = `${tag.dedupProvider || tag.providerKey}:${tag.resourceId}`;
		if (window.__iikitiLoadedTags[dedupKey]) {
			return;
		}

		if (tag.dedupProvider === 'ga4' && tag.parameters && tag.parameters.measurementId) {
			const id = String(tag.parameters.measurementId);
			if (document.querySelector(`script[src*="googletagmanager.com/gtag/js?id=${encodeURIComponent(id)}"]`)) {
				window.__iikitiLoadedTags[dedupKey] = true;
				return;
			}
			window.dataLayer = window.dataLayer || [];
			window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
			window.gtag('js', new Date());
			window.gtag('config', id);
			const s = document.createElement('script');
			s.async = true;
			s.src = `https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(id)}`;
			document.head.appendChild(s);
			window.__iikitiLoadedTags[dedupKey] = true;
			return;
		}

		if (tag.dedupProvider === 'gtm' && tag.parameters && tag.parameters.containerId) {
			const id = String(tag.parameters.containerId);
			if (document.querySelector(`script[src*="googletagmanager.com/gtm.js?id=${encodeURIComponent(id)}"]`)) {
				window.__iikitiLoadedTags[dedupKey] = true;
				return;
			}
			window.dataLayer = window.dataLayer || [];
			window.dataLayer.push({ 'gtm.start': new Date().getTime(), event: 'gtm.js' });
			const s = document.createElement('script');
			s.async = true;
			s.src = `https://www.googletagmanager.com/gtm.js?id=${encodeURIComponent(id)}`;
			document.head.appendChild(s);
			window.__iikitiLoadedTags[dedupKey] = true;
		}
	}

	function evaluateAll() {
		for (const tag of tags) {
			if (isAllowed(tag)) {
				loadTag(tag);
			}
		}
	}

	let consentSubscribed = false;
	function subscribeConsent() {
		if (!consentSubscribed && window.iikiti && window.iikiti.consent && typeof window.iikiti.consent.onChange === 'function') {
			consentSubscribed = true;
			window.iikiti.consent.onChange(evaluateAll);
		}
	}

	evaluateAll();
	subscribeConsent();
	window.addEventListener('iikiti:consent-ready', function () {
		subscribeConsent();
		evaluateAll();
	});
})();
