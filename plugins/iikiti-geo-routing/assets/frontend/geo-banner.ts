/**
 * Edge-cache-safe client-side geo suggestion banner.
 *
 * Fetches `/_iikiti/geo/context` (private, no-store) asynchronously so the
 * HTML document stays edge-cacheable. Uses external CSS (`geo-banner.css`) to
 * remain compatible with strict CSP hash mode (`style-src-attr`), validates
 * redirect URLs defensively, and checks `window.iikiti.consent.isAllowed()`
 * (plus GPC) before persisting dismissal in `localStorage`.
 */

export interface GeoContextResponse {
	geo: {
		country: string | null;
		region: string | null;
		continent: string | null;
		isEu: boolean;
		source: string;
	};
	suggestions: {
		suggestedLocale: string | null;
		suggestedCurrency: string | null;
		currentLocale: string;
		currentCurrency: string | null;
		shouldSuggest: boolean;
		bannerMessage: string | null;
		matchedRuleId: number | null;
		targetUrl: string | null;
	};
}

interface ConsentApi {
	isAllowed?: (category: string, serviceKey?: string) => boolean;
	ready?: () => Promise<unknown>;
}

const DISMISS_KEY = 'iikiti_geo_suggestion_dismissed';
const DISMISS_TTL_MS = 7 * 24 * 60 * 60 * 1000;
const SERVICE_KEY = 'iikiti-geo-routing';
let memoryDismissed = false;

export function isSafeBannerUrl(url: string | null | undefined): boolean {
	if (!url || typeof url !== 'string') {
		return false;
	}
	const trimmed = url.trim();
	if (trimmed === '' || /[\x00-\x1f\x7f\\]/.test(trimmed)) {
		return false;
	}
	if (trimmed.startsWith('/')) {
		return !trimmed.startsWith('//');
	}
	try {
		const parsed = new URL(trimmed);
		return parsed.protocol === 'https:';
	} catch {
		return false;
	}
}

export async function canUseFunctionalStorage(): Promise<boolean> {
	if (typeof navigator !== 'undefined' && (navigator as { globalPrivacyControl?: boolean }).globalPrivacyControl === true) {
		return false;
	}
	const consent = (window as { iikiti?: { consent?: ConsentApi } }).iikiti?.consent;
	if (!consent) {
		return false;
	}
	if (typeof consent.ready === 'function') {
		try {
			await consent.ready();
		} catch {
			return false;
		}
	}
	if (typeof consent.isAllowed === 'function') {
		return consent.isAllowed('functional', SERVICE_KEY) === true;
	}
	return false;
}

export async function isDismissed(): Promise<boolean> {
	if (memoryDismissed) {
		return true;
	}
	if (!(await canUseFunctionalStorage())) {
		return false;
	}
	try {
		const raw = window.localStorage.getItem(DISMISS_KEY);
		if (!raw) {
			return false;
		}
		const ts = Number(raw);
		return Number.isFinite(ts) && Date.now() - ts < DISMISS_TTL_MS;
	} catch {
		return false;
	}
}

export async function markDismissed(): Promise<void> {
	memoryDismissed = true;
	if (!(await canUseFunctionalStorage())) {
		return;
	}
	try {
		window.localStorage.setItem(DISMISS_KEY, String(Date.now()));
	} catch {
		// Fail closed to in-memory dismissal.
	}
}

export function resetBannerMemoryState(): void {
	memoryDismissed = false;
}

export function renderBanner(data: GeoContextResponse): HTMLElement | null {
	const { suggestions } = data;
	if (!suggestions.shouldSuggest || !suggestions.bannerMessage) {
		return null;
	}
	if (document.querySelector('[data-iikiti-geo-banner="true"]')) {
		return null;
	}

	const bar = document.createElement('div');
	bar.setAttribute('role', 'region');
	bar.setAttribute('aria-label', 'Region suggestion');
	bar.setAttribute('aria-live', 'polite');
	bar.dataset.iikitiGeoBanner = 'true';
	bar.className = 'iikiti-geo-banner';

	const removeBar = (): void => {
		document.removeEventListener('keydown', onKeyDown);
		bar.remove();
	};
	const onKeyDown = (event: KeyboardEvent): void => {
		if (event.key === 'Escape') {
			void markDismissed();
			removeBar();
		}
	};
	document.addEventListener('keydown', onKeyDown);

	const msg = document.createElement('span');
	msg.textContent = suggestions.bannerMessage;
	bar.appendChild(msg);

	const actions = document.createElement('div');
	actions.className = 'iikiti-geo-banner__actions';

	const labelParts: string[] = [];
	if (suggestions.suggestedLocale) labelParts.push(suggestions.suggestedLocale);
	if (suggestions.suggestedCurrency) labelParts.push(suggestions.suggestedCurrency);
	const ctaLabel = labelParts.length > 0 ? `Switch (${labelParts.join(' / ')})` : 'Switch region';

	if (isSafeBannerUrl(suggestions.targetUrl)) {
		const link = document.createElement('a');
		link.href = suggestions.targetUrl as string;
		link.textContent = ctaLabel;
		link.className = 'iikiti-geo-banner__cta';
		link.addEventListener('click', () => {
			void markDismissed();
		});
		actions.appendChild(link);
	} else if (suggestions.suggestedLocale || suggestions.suggestedCurrency) {
		const applyBtn = document.createElement('button');
		applyBtn.type = 'button';
		applyBtn.textContent = ctaLabel;
		applyBtn.className = 'iikiti-geo-banner__cta';
		applyBtn.addEventListener('click', () => {
			window.dispatchEvent(
				new CustomEvent('iikiti:geo:switch', {
					cancelable: true,
					detail: {
						locale: suggestions.suggestedLocale,
						currency: suggestions.suggestedCurrency,
						country: data.geo.country,
					},
				}),
			);
			void markDismissed();
			removeBar();
		});
		actions.appendChild(applyBtn);
	}

	const dismiss = document.createElement('button');
	dismiss.type = 'button';
	dismiss.setAttribute('aria-label', 'Dismiss region suggestion');
	dismiss.textContent = 'Dismiss';
	dismiss.className = 'iikiti-geo-banner__dismiss';
	dismiss.addEventListener('click', () => {
		void markDismissed();
		removeBar();
	});
	actions.appendChild(dismiss);

	bar.appendChild(actions);
	document.body.appendChild(bar);
	return bar;
}

export async function initGeoBanner(): Promise<void> {
	if (await isDismissed()) {
		return;
	}
	const script = document.querySelector<HTMLScriptElement>('script[data-geo-context-url]');
	const url = script?.dataset.geoContextUrl || '/_iikiti/geo/context';

	try {
		const res = await fetch(url, { credentials: 'same-origin' });
		if (!res.ok) {
			return;
		}
		const data = (await res.json()) as GeoContextResponse;
		renderBanner(data);
	} catch {
		// Fail silently; never block storefront rendering.
	}
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => {
			void initGeoBanner();
		});
	} else {
		void initGeoBanner();
	}
}
