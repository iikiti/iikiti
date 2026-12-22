/**
 * Public frontend runtime for `iikiti-popups-and-banners`.
 *
 * - Registers `popups.show`, `popups.dismiss`, and `popups.track_conversion` BEFORE
 *   `attachBrowserListeners()` emits `frontend.page.loaded` on the shared singleton.
 * - Guards async `showCampaign()` with an `inFlight` Set and re-checks the collision
 *   guard after fetching lazy popup HTML.
 * - Avoids pre-consent `/evaluate` calls for marketing-gated campaigns.
 */

import { getOrCreateSharedPipelineRuntime } from '@iikiti/pipeline-runtime';
import { FrequencyCapStore } from './frequency-cap';
import { mountPopup, type MountedPopup, type PopupCampaignConfig } from './renderer';

export interface PopupsRuntimeConfig {
	siteId: number;
	endpoints: {
		evaluate: string;
		beacon: string;
	};
	campaigns: PopupCampaignConfig[];
}

function isGpcActive(): boolean {
	return typeof navigator !== 'undefined' && (navigator as { globalPrivacyControl?: boolean }).globalPrivacyControl === true;
}

function hasConsent(category: string): boolean {
	if (isGpcActive()) return false;
	const consent = (window as { iikiti?: { consent?: { isAllowed?: (c: string) => boolean } } }).iikiti?.consent;
	if (!consent || typeof consent.isAllowed !== 'function') {
		return false;
	}
	try {
		return consent.isAllowed(category);
	} catch {
		return false;
	}
}

export function matchesClientTargeting(rules: Record<string, unknown>, context: Record<string, unknown>, depth = 0): boolean {
	if (depth > 8) return false;
	if (!rules || Object.keys(rules).length === 0) return true;
	if (Array.isArray(rules.all)) {
		return rules.all.every((r) => typeof r === 'object' && r !== null && matchesClientTargeting(r as Record<string, unknown>, context, depth + 1));
	}
	if (Array.isArray(rules.any)) {
		if (rules.any.length === 0) return true;
		return rules.any.some((r) => typeof r === 'object' && r !== null && matchesClientTargeting(r as Record<string, unknown>, context, depth + 1));
	}
	const field = typeof rules.field === 'string' ? rules.field : '';
	const op = typeof rules.op === 'string' ? rules.op : 'eq';
	const expected = rules.value;
	if (!field) return false;

	const blocked = new Set(['__proto__', 'constructor', 'prototype']);
	let actual: unknown = context;
	for (const seg of field.split('.')) {
		if (blocked.has(seg) || actual === null || typeof actual !== 'object' || !Object.hasOwn(actual as object, seg)) {
			actual = null;
			break;
		}
		actual = (actual as Record<string, unknown>)[seg];
	}

	if (op === 'exists') {
		const present = actual !== null && actual !== '' && actual !== undefined && (!Array.isArray(actual) || actual.length > 0);
		return expected === false ? !present : present;
	}
	if (actual === null || actual === undefined) {
		return op === 'neq' || op === 'not_in';
	}
	const actStr = String(actual).toLowerCase();
	switch (op) {
		case 'eq': return actStr === String(expected ?? '').toLowerCase();
		case 'neq': return actStr !== String(expected ?? '').toLowerCase();
		case 'contains': {
			const needle = String(expected ?? '').toLowerCase();
			return needle !== '' && actStr.includes(needle);
		}
		case 'starts_with': return actStr.startsWith(String(expected ?? '').toLowerCase());
		case 'in': return Array.isArray(expected) && expected.map((v) => String(v).toLowerCase()).includes(actStr);
		case 'not_in': return !Array.isArray(expected) || !expected.map((v) => String(v).toLowerCase()).includes(actStr);
		default: return false;
	}
}

function buildClientContext(): Record<string, unknown> {
	const params = new URLSearchParams(window.location.search);
	const query: Record<string, string> = {};
	const utm: Record<string, string> = {};
	for (const [k, v] of params.entries()) {
		query[k] = v;
		if (k.startsWith('utm_')) {
			utm[k.slice(4)] = v;
		}
	}
	const lang = (navigator.language || 'en').toLowerCase();
	return {
		url: { path: window.location.pathname, query },
		referrer: document.referrer || '',
		locale: { tag: lang, language: lang.split('-')[0] || 'en' },
		utm,
		device: { type: window.innerWidth < 768 ? 'mobile' : 'desktop' },
	};
}

export class PopupsController {
	private config: PopupsRuntimeConfig;
	private capStore: FrequencyCapStore;
	private bySlug = new Map<string, PopupCampaignConfig>();
	private mounted = new Map<string, MountedPopup>();
	private inFlight = new Set<string>();
	private serverDecisions = new Map<string, { eligible: boolean; variantKey: string }>();
	private lastPopupShownAt = 0;
	private consentCheck: (category: string) => boolean;
	private fetchImpl: typeof fetch;

	constructor(
		config: PopupsRuntimeConfig,
		capStore?: FrequencyCapStore,
		consentCheck?: (category: string) => boolean,
		fetchImpl?: typeof fetch,
	) {
		this.config = config;
		this.consentCheck = consentCheck ?? hasConsent;
		this.fetchImpl = fetchImpl ?? globalThis.fetch;
		this.capStore = capStore ?? new FrequencyCapStore({ hasConsent: this.consentCheck, isGpcActive });
		for (const c of config.campaigns) {
			this.bySlug.set(c.slug, c);
		}
	}

	private hasCollision(campaign: PopupCampaignConfig): string | null {
		if (campaign.type === 'modal' || campaign.type === 'slide_in') {
			for (const active of this.mounted.values()) {
				if (active.type === campaign.type) {
					return 'collision_guard';
				}
			}
			const globalCooldownMs = 1500;
			if (this.lastPopupShownAt > 0 && Date.now() - this.lastPopupShownAt < globalCooldownMs) {
				return 'global_cooldown';
			}
		}
		return null;
	}

	async showCampaign(slug: string): Promise<{ shown: boolean; reason: string }> {
		const campaign = this.bySlug.get(slug);
		if (!campaign) return { shown: false, reason: 'not_found' };
		if (this.mounted.has(slug) || this.inFlight.has(slug)) {
			return { shown: false, reason: 'already_open' };
		}

		if (campaign.requireMarketingConsent && !this.consentCheck('marketing')) {
			return { shown: false, reason: 'marketing_consent_required' };
		}

		const urlPath = window.location.pathname;
		if (!this.capStore.isEligible(slug, campaign.frequencyCap, urlPath)) {
			return { shown: false, reason: 'frequency_capped' };
		}

		const context = buildClientContext();
		if (campaign.requiresServerEval) {
			const decision = this.serverDecisions.get(slug);
			if (!decision?.eligible) return { shown: false, reason: 'targeting_mismatch' };
		} else if (!matchesClientTargeting(campaign.targeting, context)) {
			return { shown: false, reason: 'targeting_mismatch' };
		}

		const preCollision = this.hasCollision(campaign);
		if (preCollision) return { shown: false, reason: preCollision };

		this.inFlight.add(slug);
		try {
			let html = campaign.inlineHtml ?? '';
			let css = campaign.inlineCss ?? '';
			let variantKey = this.serverDecisions.get(slug)?.variantKey ?? 'default';

			if (!html) {
				try {
					const resp = await this.fetchImpl(campaign.renderUrl, {
						method: 'GET',
						credentials: 'same-origin',
						headers: { Accept: 'application/json' },
					});
					if (!resp.ok) return { shown: false, reason: 'fetch_failed' };
					const data = (await resp.json()) as { html?: string; css?: string; variantKey?: string };
					html = data.html ?? '';
					css = data.css ?? '';
					if (data.variantKey) variantKey = data.variantKey;
				} catch {
					return { shown: false, reason: 'network_error' };
				}
			}

			if (!html) return { shown: false, reason: 'empty_content' };

			// Re-check collision guard & mounted map after async fetch.
			if (this.mounted.has(slug)) return { shown: false, reason: 'already_open' };
			const postCollision = this.hasCollision(campaign);
			if (postCollision) return { shown: false, reason: postCollision };

			const mounted = mountPopup(campaign, html, css, variantKey, {
				onDismiss: (s, reason) => {
					this.mounted.delete(s);
					this.capStore.recordDismiss(s, campaign.frequencyCap, urlPath);
					this.sendBeacon(s, 'dismiss', variantKey);
					window.dispatchEvent(new CustomEvent('iikiti:popup:dismissed', {
						detail: { campaignId: campaign.id, slug: s, type: campaign.type, reason, siteId: this.config.siteId, urlPath },
					}));
				},
				onConvert: (s, goalKey) => {
					this.capStore.recordConversion(s, campaign.frequencyCap, urlPath);
					this.sendBeacon(s, 'conversion', variantKey, goalKey);
					window.dispatchEvent(new CustomEvent('iikiti:popup:converted', {
						detail: { campaignId: campaign.id, slug: s, type: campaign.type, goalKey, variantKey, siteId: this.config.siteId, urlPath },
					}));
				},
				onClick: (s) => {
					this.sendBeacon(s, 'click', variantKey);
				},
			});

			this.mounted.set(slug, mounted);
			if (campaign.type === 'modal' || campaign.type === 'slide_in') {
				this.lastPopupShownAt = Date.now();
			}
			this.capStore.recordImpression(slug, campaign.frequencyCap, urlPath);
			this.sendBeacon(slug, 'impression', variantKey);
			window.dispatchEvent(new CustomEvent('iikiti:popup:displayed', {
				detail: { campaignId: campaign.id, slug, type: campaign.type, placement: campaign.placement, variantKey, siteId: this.config.siteId, urlPath },
			}));

			return { shown: true, reason: 'displayed' };
		} finally {
			this.inFlight.delete(slug);
		}
	}

	dismissCampaign(slug: string, reason = 'pipeline'): boolean {
		const active = this.mounted.get(slug);
		if (!active) return false;
		active.destroy(reason);
		return true;
	}

	trackConversion(slug: string, goalKey = 'pipeline'): boolean {
		const campaign = this.bySlug.get(slug);
		if (!campaign) return false;
		this.capStore.recordConversion(slug, campaign.frequencyCap, window.location.pathname);
		this.sendBeacon(slug, 'conversion', this.serverDecisions.get(slug)?.variantKey ?? 'default', goalKey);
		return true;
	}

	private sendBeacon(slug: string, metric: string, variantKey: string, goalKey = 'default'): void {
		if (!this.consentCheck('analytics')) return;
		const payload = JSON.stringify({
			slug,
			metric,
			variantKey,
			goalKey,
			urlPath: window.location.pathname,
		});
		try {
			if (typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function') {
				navigator.sendBeacon(this.config.endpoints.beacon, new Blob([payload], { type: 'application/json' }));
			} else {
				void this.fetchImpl(this.config.endpoints.beacon, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: payload,
					keepalive: true,
				});
			}
		} catch {
			// Ignore beacon failures
		}
	}

	async evaluateServerRules(): Promise<void> {
		// Never send URL/UTM/referrer context pre-consent for marketing-gated campaigns.
		const serverSlugs = this.config.campaigns
			.filter((c) => c.requiresServerEval && (!c.requireMarketingConsent || this.consentCheck('marketing')))
			.map((c) => c.slug);
		if (serverSlugs.length === 0) return;

		try {
			const resp = await this.fetchImpl(this.config.endpoints.evaluate, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ slugs: serverSlugs, context: buildClientContext() }),
			});
			if (!resp.ok) return;
			const data = (await resp.json()) as { decisions?: Record<string, { eligible: boolean; variantKey: string }> };
			for (const [slug, decision] of Object.entries(data.decisions ?? {})) {
				this.serverDecisions.set(slug, decision);
			}
		} catch {
			// Fail closed on evaluate errors
		}
	}

	async evaluateImmediateCampaigns(): Promise<void> {
		for (const campaign of this.config.campaigns) {
			const mode = String(campaign.trigger?.mode ?? 'immediate');
			if (mode === 'immediate' && campaign.trigger?.pipelineManaged !== true) {
				await this.showCampaign(campaign.slug);
			}
		}
	}
}

async function bootstrap(): Promise<void> {
	const el = document.getElementById('iikiti-popups-config');
	if (!el?.textContent) return;

	let config: PopupsRuntimeConfig;
	try {
		config = JSON.parse(el.textContent) as PopupsRuntimeConfig;
	} catch {
		return;
	}
	if (!Array.isArray(config.campaigns) || config.campaigns.length === 0) return;

	const controller = new PopupsController(config);
	await controller.evaluateServerRules();

	// Register handlers BEFORE attachBrowserListeners() emits frontend.page.loaded.
	await getOrCreateSharedPipelineRuntime({
		hasConsent,
		actionHandlers: {
			'popups.show': async (node, inputs) => {
				const slug = String(inputs.campaignSlug ?? node.config?.campaignSlug ?? '');
				const result = await controller.showCampaign(slug);
				return { status: 'continue', outputs: result };
			},
			'popups.dismiss': (node, inputs) => {
				const slug = String(inputs.campaignSlug ?? node.config?.campaignSlug ?? '');
				return { status: 'continue', outputs: { dismissed: controller.dismissCampaign(slug) } };
			},
			'popups.track_conversion': (node, inputs) => {
				const slug = String(inputs.campaignSlug ?? node.config?.campaignSlug ?? '');
				const goalKey = String(inputs.goalKey ?? node.config?.goalKey ?? 'pipeline');
				return { status: 'continue', outputs: { tracked: controller.trackConversion(slug, goalKey) } };
			},
		},
	});

	await controller.evaluateImmediateCampaigns();

	const reEvaluate = () => {
		void controller.evaluateServerRules().then(() => controller.evaluateImmediateCampaigns());
	};
	window.addEventListener('iikiti:consent:changed', reEvaluate);
	window.addEventListener('iikiti:consent-ready', reEvaluate);
}

if (typeof document !== 'undefined') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => {
			void bootstrap();
		});
	} else {
		void bootstrap();
	}
}
