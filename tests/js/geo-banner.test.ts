import { describe, expect, it, beforeEach } from 'bun:test';
import {
	isSafeBannerUrl,
	canUseFunctionalStorage,
	resetBannerMemoryState,
} from '../../plugins/iikiti-geo-routing/assets/frontend/geo-banner.ts';

describe('iikiti-geo-routing geo-banner helpers', () => {
	beforeEach(() => {
		resetBannerMemoryState();
	});

	it('validates safe banner target URLs', () => {
		expect(isSafeBannerUrl('/ca')).toBe(true);
		expect(isSafeBannerUrl('/en-ca/shop?ref=geo')).toBe(true);
		expect(isSafeBannerUrl('https://ca.example.com/shop')).toBe(true);

		expect(isSafeBannerUrl('//evil.example/phish')).toBe(false);
		expect(isSafeBannerUrl('/\\evil.com')).toBe(false);
		expect(isSafeBannerUrl('javascript:alert(1)')).toBe(false);
		expect(isSafeBannerUrl('http://insecure.example')).toBe(false);
		expect(isSafeBannerUrl('')).toBe(false);
		expect(isSafeBannerUrl(null)).toBe(false);
	});

	it('checks window.iikiti.consent.isAllowed() and respects GPC', async () => {
		(globalThis as any).window = {
			iikiti: {
				consent: {
					ready: async () => true,
					isAllowed: (cat: string, key?: string) => cat === 'functional' && key === 'iikiti-geo-routing',
				},
			},
		};
		(globalThis as any).navigator = { globalPrivacyControl: false };
		expect(await canUseFunctionalStorage()).toBe(true);

		(globalThis as any).navigator = { globalPrivacyControl: true };
		expect(await canUseFunctionalStorage()).toBe(false);

		(globalThis as any).navigator = { globalPrivacyControl: false };
		(globalThis as any).window = {
			iikiti: {
				consent: {
					isAllowed: () => false,
				},
			},
		};
		expect(await canUseFunctionalStorage()).toBe(false);
	});
});
