export interface ConsentModePayload {
	ad_storage: 'granted' | 'denied';
	analytics_storage: 'granted' | 'denied';
	ad_user_data: 'granted' | 'denied';
	ad_personalization: 'granted' | 'denied';
	functionality_storage: 'granted' | 'denied';
	personalization_storage: 'granted' | 'denied';
	security_storage: 'granted';
}

export function buildConsentModePayload(
	categories: Record<string, boolean>,
	ready: boolean,
	gpcActive: boolean
): ConsentModePayload {
	const analytics = ready && categories.analytics === true;
	const marketing = ready && categories.marketing === true && !gpcActive;
	const functional = ready && categories.functional === true;

	return {
		ad_storage: marketing ? 'granted' : 'denied',
		analytics_storage: analytics ? 'granted' : 'denied',
		ad_user_data: marketing ? 'granted' : 'denied',
		ad_personalization: marketing ? 'granted' : 'denied',
		functionality_storage: functional ? 'granted' : 'denied',
		personalization_storage: functional ? 'granted' : 'denied',
		security_storage: 'granted',
	};
}

export function pushConsentModeUpdate(
	targetWindow: Record<string, unknown>,
	payload: ConsentModePayload
): void {
	const gtag = targetWindow.gtag;
	if (typeof gtag === 'function') {
		gtag('consent', 'update', payload);
	}
}
