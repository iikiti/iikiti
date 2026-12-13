import { isInTrafficAllocation, selectExclusionGroupExperiment, selectVariant } from './bucketer';

const VISITOR_COOKIE = 'iikiti_exp_id';
const STORAGE_PREFIX = 'iikiti:exp:';
const STORAGE_KEY = 'iikiti:exp:assignments';
const COOKIE_MAX_AGE = 90 * 86400;

export interface ExperimentVariantConfig {
	key: string;
	isControl: boolean;
	weightBps?: number;
	priority: number;
	rules?: Record<string, unknown>;
}

export interface ExperimentConfigItem {
	id: number;
	slug: string;
	kind: 'ab_test' | 'personalization';
	scope: 'block' | 'page';
	deliveryMode: 'swap' | 'redirect';
	exclusionGroup: string | null;
	trafficAllocationBps: number;
	salt?: string;
	requiresServerEval: boolean;
	variants: ExperimentVariantConfig[];
	ctaGoals: Array<{ key: string; selector: string; ctaKey: string }>;
	pageViewGoals?: Array<{ key: string; targetPath: string }>;
}

export interface ExperimentsRuntimeConfig {
	siteId: number;
	consentEnforced: boolean;
	endpoints: { evaluate: string; beacon: string; pageVariant: string };
	experiments: ExperimentConfigItem[];
}

function cssEscape(value: string): string {
	if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
		return CSS.escape(value);
	}
	return value.replace(/[^a-zA-Z0-9_-]/g, '\\$&');
}

export function isAnalyticsConsented(config: ExperimentsRuntimeConfig): boolean {
	if (typeof navigator !== 'undefined' && (navigator as { globalPrivacyControl?: boolean }).globalPrivacyControl === true) {
		return false;
	}
	if (!config.consentEnforced) {
		return true;
	}
	const cmp = (window as unknown as {
		iikiti?: { consent?: { isAllowed?: (cat: string, service?: string) => boolean; onChange?: (cb: () => void) => void } };
	}).iikiti?.consent;
	if (cmp && typeof cmp.isAllowed === 'function') {
		return Boolean(cmp.isAllowed('analytics', 'iikiti-experiments'));
	}
	return false;
}

export function clearConsentedStorage(): void {
	try {
		const secure = typeof location !== 'undefined' && location.protocol === 'https:' ? '; Secure' : '';
		document.cookie = `${VISITOR_COOKIE}=; Max-Age=0; Path=/; SameSite=Lax${secure}`;
		if (typeof window !== 'undefined' && window.localStorage) {
			const keysToRemove: string[] = [];
			for (let i = 0; i < window.localStorage.length; i++) {
				const k = window.localStorage.key(i);
				if (k && k.startsWith(STORAGE_PREFIX)) {
					keysToRemove.push(k);
				}
			}
			for (const k of keysToRemove) {
				window.localStorage.removeItem(k);
			}
		}
	} catch {
		// Ignore storage access errors in restricted contexts.
	}
}

export function readUrlUtmParams(search: string): Record<string, string> {
	const utm: Record<string, string> = {};
	try {
		const params = new URLSearchParams(search);
		for (const key of ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content']) {
			const val = params.get(key);
			if (val) utm[key] = val;
		}
	} catch {
		// Ignore malformed query string.
	}
	return utm;
}

export function evaluateClientRule(rule: Record<string, unknown>, ctx: { locale: string; utm: Record<string, string> }, depth = 0): boolean {
	if (depth > 8) return false;
	if (!rule || Object.keys(rule).length === 0) return true;
	if (Array.isArray(rule.all)) {
		return rule.all.every((c) => typeof c === 'object' && c !== null && evaluateClientRule(c as Record<string, unknown>, ctx, depth + 1));
	}
	if (Array.isArray(rule.any)) {
		return rule.any.length === 0 || rule.any.some((c) => typeof c === 'object' && c !== null && evaluateClientRule(c as Record<string, unknown>, ctx, depth + 1));
	}
	const field = typeof rule.field === 'string' ? rule.field : '';
	const op = typeof rule.op === 'string' ? rule.op : 'eq';
	const expected = rule.value;
	if (!field) return false;

	let actual: string | null = null;
	const normLocale = ctx.locale.toLowerCase().replace(/_/g, '-');
	if (field === 'locale' || field === 'locale.tag') {
		actual = normLocale;
	} else if (field === 'locale.language') {
		actual = normLocale.split('-')[0] || '';
	} else if (field === 'locale.region') {
		const subtags = normLocale.split('-').slice(1);
		actual = subtags.find((s) => /^(?:[a-z]{2}|[0-9]{3})$/.test(s)) || '';
	} else if (field.startsWith('utm.')) {
		actual = ctx.utm[field.slice(4)] ?? null;
	} else {
		return false;
	}

	if (op === 'exists') {
		const hasVal = actual !== null && actual !== '';
		return expected === false ? !hasVal : hasVal;
	}
	if (actual === null) return op === 'neq' || op === 'not_in';
	const actLower = actual.toLowerCase();
	if (op === 'eq') return typeof expected === 'string' && actLower === expected.toLowerCase();
	if (op === 'neq') return typeof expected !== 'string' || actLower !== expected.toLowerCase();
	if (op === 'contains') return typeof expected === 'string' && expected !== '' && actLower.includes(expected.toLowerCase());
	if (op === 'in') return Array.isArray(expected) && expected.some((v) => String(v).toLowerCase() === actLower);
	if (op === 'not_in') return !Array.isArray(expected) || !expected.some((v) => String(v).toLowerCase() === actLower);
	return false;
}

function getOrCreateConsentedVisitorId(): string {
	const match = document.cookie.match(new RegExp(`(?:^|; )${VISITOR_COOKIE}=([a-f0-9-]{16,64})`, 'i'));
	if (match?.[1]) return match[1].toLowerCase();
	const id = (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function')
		? crypto.randomUUID().replace(/-/g, '')
		: `${Date.now().toString(16)}${Math.random().toString(16).slice(2, 18)}`;
	const secure = location.protocol === 'https:' ? '; Secure' : '';
	document.cookie = `${VISITOR_COOKIE}=${id}; Max-Age=${COOKIE_MAX_AGE}; Path=/; SameSite=Lax${secure}`;
	return id;
}

function readConfig(): ExperimentsRuntimeConfig | null {
	const el = document.getElementById('iikiti-experiments-config');
	if (!el || el.tagName !== 'SCRIPT' || el.getAttribute('type') !== 'application/json') return null;
	try {
		const parsed = JSON.parse(el.textContent || '');
		return parsed && Array.isArray(parsed.experiments) ? (parsed as ExperimentsRuntimeConfig) : null;
	} catch {
		return null;
	}
}

function swapSlot(slug: string, variantKey: string, serverHtml?: string | null): void {
	const slots = document.querySelectorAll<HTMLElement>(`[data-iikiti-exp-slot="${cssEscape(slug)}"]`);
	slots.forEach((slot) => {
		if (typeof serverHtml === 'string' && serverHtml !== '') {
			slot.innerHTML = serverHtml;
		} else {
			const tpl = slot.querySelector<HTMLTemplateElement>(`template[data-iikiti-exp-variant="${cssEscape(variantKey)}"]`);
			if (tpl) {
				slot.innerHTML = '';
				slot.appendChild(tpl.content.cloneNode(true));
			}
		}
		slot.classList.remove('iikiti-exp-pending');
	});
}

function sendBeacon(endpoint: string, events: Array<{ experiment: string; variant: string; goal?: string }>): void {
	if (!events.length) return;
	const body = JSON.stringify({ events });
	if (typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function') {
		navigator.sendBeacon(endpoint, new Blob([body], { type: 'application/json' }));
		return;
	}
	void fetch(endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body, keepalive: true });
}

export function initExperimentsRuntime(): void {
	const win = window as unknown as { __iikitiExperimentsInitialized?: boolean; iikiti?: { consent?: { onChange?: (cb: () => void) => void } } };
	if (win.__iikitiExperimentsInitialized) return;
	win.__iikitiExperimentsInitialized = true;

	const config = readConfig();
	if (!config || !config.experiments.length) return;

	// Bounded anti-flicker safety reveal
	document.querySelectorAll<HTMLElement>('[data-iikiti-exp-slot].iikiti-exp-pending').forEach((slot) => {
		const ms = Math.min(1000, Math.max(50, Number(slot.getAttribute('data-iikiti-exp-timeout') || 250)));
		setTimeout(() => slot.classList.remove('iikiti-exp-pending'), ms);
	});

	const consented = isAnalyticsConsented(config);
	if (!consented) {
		clearConsentedStorage();
	}

	const subjectKey = consented
		? `v:${getOrCreateConsentedVisitorId()}`
		: `e:${Date.now().toString(16)}-${Math.random().toString(16).slice(2, 10)}`;

	const utm = readUrlUtmParams(location.search);
	const clientCtx = { locale: document.documentElement.lang || navigator.language || 'en', utm };

	const exclusionGroups = new Map<string, string[]>();
	for (const exp of config.experiments) {
		if (exp.exclusionGroup) {
			const list = exclusionGroups.get(exp.exclusionGroup) || [];
			list.push(exp.slug);
			exclusionGroups.set(exp.exclusionGroup, list);
		}
	}

	const activeAssignments = new Map<string, string>();
	const serverEvalSlugs: string[] = [];
	const exposureEvents: Array<{ experiment: string; variant: string; goal?: string }> = [];

	for (const exp of config.experiments) {
		if (exp.exclusionGroup) {
			const groupSlugs = exclusionGroups.get(exp.exclusionGroup) || [];
			if (selectExclusionGroupExperiment(config.siteId, exp.exclusionGroup, subjectKey, groupSlugs) !== exp.slug) {
				continue;
			}
		}
		if (exp.requiresServerEval) {
			serverEvalSlugs.push(exp.slug);
			continue;
		}

		let variantKey: string | null = null;
		if (exp.kind === 'personalization') {
			const control = exp.variants.find((v) => v.isControl);
			variantKey = control?.key ?? null;
			for (const v of exp.variants) {
				if (!v.isControl && v.rules && evaluateClientRule(v.rules, clientCtx)) {
					variantKey = v.key;
					break;
				}
			}
		} else {
			if (!exp.salt || !isInTrafficAllocation(exp.salt, subjectKey, exp.trafficAllocationBps)) {
				continue;
			}
			variantKey = selectVariant(
				exp.salt,
				subjectKey,
				exp.variants.map((v) => ({ key: v.key, weightBps: v.weightBps ?? 0 })),
			);
		}

		if (!variantKey) continue;
		activeAssignments.set(exp.slug, variantKey);
		const chosen = exp.variants.find((v) => v.key === variantKey);
		if (chosen && !chosen.isControl) {
			if (exp.scope === 'block') {
				swapSlot(exp.slug, variantKey);
			} else if (exp.scope === 'page' && exp.deliveryMode === 'redirect') {
				void fetch(`${config.endpoints.pageVariant}/${encodeURIComponent(exp.slug)}/${encodeURIComponent(variantKey)}`, { credentials: 'same-origin' })
					.then((r) => (r.ok ? r.json() : null))
					.then((data) => {
						const path = data?.payload?.redirectPath;
						if (typeof path === 'string' && path.startsWith('/') && !path.startsWith('//') && path !== location.pathname) {
							location.replace(path);
						}
					})
					.catch(() => {});
			}
		}
		exposureEvents.push({ experiment: exp.slug, variant: variantKey });

		// Page-view goals matching current path
		for (const pvg of exp.pageViewGoals || []) {
			if (!pvg.targetPath || location.pathname === pvg.targetPath) {
				exposureEvents.push({ experiment: exp.slug, variant: variantKey, goal: pvg.key });
			}
		}
	}

	if (consented) {
		try {
			window.localStorage?.setItem(STORAGE_KEY, JSON.stringify(Object.fromEntries(activeAssignments)));
		} catch {
			// Ignore storage quota errors.
		}
	}

	sendBeacon(config.endpoints.beacon, exposureEvents);

	if (serverEvalSlugs.length > 0) {
		void fetch(config.endpoints.evaluate, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			credentials: 'same-origin',
			body: JSON.stringify({ slugs: serverEvalSlugs, utm }),
		})
			.then((res) => (res.ok ? res.json() : null))
			.then((data) => {
				if (!data || typeof data.assignments !== 'object') return;
				const serverExposures: Array<{ experiment: string; variant: string }> = [];
				for (const [slug, assignment] of Object.entries(data.assignments as Record<string, { variantKey?: string; html?: string | null }>)) {
					if (assignment?.variantKey) {
						activeAssignments.set(slug, assignment.variantKey);
						swapSlot(slug, assignment.variantKey, assignment.html);
						serverExposures.push({ experiment: slug, variant: assignment.variantKey });
					}
				}
				sendBeacon(config.endpoints.beacon, serverExposures);
			})
			.catch(() => {});
	}

	document.addEventListener('click', (event) => {
		const target = event.target instanceof Element ? event.target : null;
		if (!target) return;
		const goalEvents: Array<{ experiment: string; variant: string; goal: string }> = [];
		for (const exp of config.experiments) {
			const variant = activeAssignments.get(exp.slug);
			if (!variant) continue;
			for (const goal of exp.ctaGoals) {
				const matchedByAttr = goal.ctaKey && target.closest(`[data-iikiti-goal="${cssEscape(goal.ctaKey)}"]`);
				let matchedBySelector = false;
				if (!matchedByAttr && goal.selector) {
					try {
						matchedBySelector = Boolean(target.closest(goal.selector));
					} catch {
						matchedBySelector = false;
					}
				}
				if (matchedByAttr || matchedBySelector) {
					goalEvents.push({ experiment: exp.slug, variant, goal: goal.key });
				}
			}
		}
		if (goalEvents.length > 0) {
			sendBeacon(config.endpoints.beacon, goalEvents);
		}
	});

	const handleConsentUpdate = () => {
		if (!isAnalyticsConsented(config)) {
			clearConsentedStorage();
		}
	};
	win.iikiti?.consent?.onChange?.(handleConsentUpdate);
	window.addEventListener('iikiti:consent-ready', handleConsentUpdate);
	window.addEventListener('iikiti:consent-mode-update', handleConsentUpdate);
}

if (typeof document !== 'undefined' && typeof document.getElementById === 'function') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initExperimentsRuntime, { once: true });
	} else {
		initExperimentsRuntime();
	}
}
