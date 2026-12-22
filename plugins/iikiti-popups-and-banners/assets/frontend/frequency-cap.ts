/**
 * Consent-tiered frequency capping engine for `iikiti-popups-and-banners`.
 *
 * Persists bounded JSON in `localStorage['iikiti_popup_caps']` (max 64 entries,
 * LRU eviction) ONLY when `functional` consent is granted and GPC is inactive;
 * otherwise fails closed to an in-memory Map for the current page load.
 *
 * Merges in-memory entries if `functional` consent is granted mid-session so
 * dismissed popups do not immediately reappear.
 */

export const STORAGE_KEY = 'iikiti_popup_caps';
export const MAX_CAP_ENTRIES = 64;

export interface FrequencyCapConfig {
	maxImpressions?: number;
	windowHours?: number;
	cooldownHoursAfterDismiss?: number;
	suppressAfterConversion?: boolean;
	capScope?: 'site' | 'page';
}

export interface CampaignCapState {
	impressions: number;
	firstImpressionAt: number;
	lastImpressionAt: number;
	dismissedAt: number | null;
	convertedAt: number | null;
	lastAccessAt: number;
}

export interface CapStoreOptions {
	hasConsent: (category: string) => boolean;
	isGpcActive: () => boolean;
	now?: () => number;
	storage?: Storage | null;
}

function emptyState(now: number): CampaignCapState {
	return {
		impressions: 0,
		firstImpressionAt: 0,
		lastImpressionAt: 0,
		dismissedAt: null,
		convertedAt: null,
		lastAccessAt: now,
	};
}

function mergeStates(a: CampaignCapState, b: CampaignCapState): CampaignCapState {
	return {
		impressions: Math.max(a.impressions, b.impressions),
		firstImpressionAt: a.firstImpressionAt && b.firstImpressionAt
			? Math.min(a.firstImpressionAt, b.firstImpressionAt)
			: (a.firstImpressionAt || b.firstImpressionAt),
		lastImpressionAt: Math.max(a.lastImpressionAt, b.lastImpressionAt),
		dismissedAt: a.dismissedAt && b.dismissedAt
			? Math.max(a.dismissedAt, b.dismissedAt)
			: (a.dismissedAt ?? b.dismissedAt),
		convertedAt: a.convertedAt && b.convertedAt
			? Math.max(a.convertedAt, b.convertedAt)
			: (a.convertedAt ?? b.convertedAt),
		lastAccessAt: Math.max(a.lastAccessAt, b.lastAccessAt),
	};
}

export class FrequencyCapStore {
	private memory = new Map<string, CampaignCapState>();
	private hasConsent: (category: string) => boolean;
	private isGpcActive: () => boolean;
	private now: () => number;
	private storage: Storage | null;
	private storageFailed = false;

	constructor(options: CapStoreOptions) {
		this.hasConsent = options.hasConsent;
		this.isGpcActive = options.isGpcActive;
		this.now = options.now ?? (() => Date.now());
		this.storage = options.storage !== undefined
			? options.storage
			: (typeof globalThis !== 'undefined' && 'localStorage' in globalThis ? globalThis.localStorage : null);
	}

	private canPersist(): boolean {
		return !this.storageFailed && !this.isGpcActive() && this.hasConsent('functional') && this.storage !== null;
	}

	private readAll(): Record<string, CampaignCapState> {
		const memEntries = Object.fromEntries(this.memory.entries());
		if (!this.canPersist()) {
			return memEntries;
		}
		try {
			const raw = this.storage?.getItem(STORAGE_KEY);
			if (!raw) return memEntries;
			const parsed = JSON.parse(raw);
			if (typeof parsed !== 'object' || parsed === null || Array.isArray(parsed)) {
				return memEntries;
			}
			const stored = parsed as Record<string, CampaignCapState>;
			// Merge any in-memory entries recorded prior to mid-session consent grant.
			for (const [k, memVal] of Object.entries(memEntries)) {
				stored[k] = stored[k] ? mergeStates(stored[k], memVal) : memVal;
			}
			return stored;
		} catch {
			this.storageFailed = true;
			return memEntries;
		}
	}

	private writeAll(map: Record<string, CampaignCapState>): void {
		const entries = Object.entries(map);
		if (entries.length > MAX_CAP_ENTRIES) {
			entries.sort((a, b) => (a[1].lastAccessAt ?? 0) - (b[1].lastAccessAt ?? 0));
			map = Object.fromEntries(entries.slice(entries.length - MAX_CAP_ENTRIES));
		}

		this.memory = new Map(Object.entries(map));
		if (!this.canPersist()) {
			return;
		}
		try {
			this.storage?.setItem(STORAGE_KEY, JSON.stringify(map));
		} catch {
			// Quota exceeded or restricted storage: stay in memory consistently for this session.
			this.storageFailed = true;
		}
	}

	private keyFor(slug: string, cap: FrequencyCapConfig, urlPath: string): string {
		return cap.capScope === 'page' ? `${slug}::${urlPath}` : slug;
	}

	isEligible(slug: string, cap: FrequencyCapConfig, urlPath: string): boolean {
		const now = this.now();
		const all = this.readAll();
		const state = all[this.keyFor(slug, cap, urlPath)];
		if (!state) return true;

		if (cap.suppressAfterConversion !== false && state.convertedAt !== null) {
			return false;
		}

		const dismissHours = cap.cooldownHoursAfterDismiss ?? 0;
		if (dismissHours > 0 && state.dismissedAt !== null) {
			if (now - state.dismissedAt < dismissHours * 3600 * 1000) {
				return false;
			}
		}

		const maxImpressions = cap.maxImpressions ?? 0;
		if (maxImpressions > 0) {
			const windowHours = cap.windowHours ?? 24;
			if (windowHours <= 0) {
				// Non-positive windowHours means lifetime/session cap.
				if (state.impressions >= maxImpressions) {
					return false;
				}
			} else {
				const windowMs = windowHours * 3600 * 1000;
				if (state.firstImpressionAt > 0 && now - state.firstImpressionAt < windowMs) {
					if (state.impressions >= maxImpressions) {
						return false;
					}
				}
			}
		}

		return true;
	}

	recordImpression(slug: string, cap: FrequencyCapConfig, urlPath: string): void {
		const now = this.now();
		const key = this.keyFor(slug, cap, urlPath);
		const all = this.readAll();
		const prev = all[key] ?? emptyState(now);
		const windowHours = cap.windowHours ?? 24;

		if (windowHours > 0) {
			const windowMs = windowHours * 3600 * 1000;
			if (prev.firstImpressionAt > 0 && now - prev.firstImpressionAt >= windowMs) {
				prev.impressions = 0;
				prev.firstImpressionAt = now;
			} else if (prev.firstImpressionAt === 0) {
				prev.firstImpressionAt = now;
			}
		} else if (prev.firstImpressionAt === 0) {
			prev.firstImpressionAt = now;
		}

		prev.impressions += 1;
		prev.lastImpressionAt = now;
		prev.lastAccessAt = now;
		all[key] = prev;
		this.writeAll(all);
	}

	recordDismiss(slug: string, cap: FrequencyCapConfig, urlPath: string): void {
		const now = this.now();
		const key = this.keyFor(slug, cap, urlPath);
		const all = this.readAll();
		const prev = all[key] ?? emptyState(now);
		prev.dismissedAt = now;
		prev.lastAccessAt = now;
		all[key] = prev;
		this.writeAll(all);
	}

	recordConversion(slug: string, cap: FrequencyCapConfig, urlPath: string): void {
		const now = this.now();
		const key = this.keyFor(slug, cap, urlPath);
		const all = this.readAll();
		const prev = all[key] ?? emptyState(now);
		prev.convertedAt = now;
		prev.lastAccessAt = now;
		all[key] = prev;
		this.writeAll(all);
	}
}
