import { test, expect, mock } from 'bun:test';

const bannerSveltePath = new URL('../../plugins/consent-management/assets/svelte/consent/ConsentBanner.svelte', import.meta.url).pathname;
mock.module(bannerSveltePath, () => ({ default: function MockConsentBanner() {} }));

const { mount, unmount } = await import('svelte');

test('consent-banner module exports cleanly and registers window.iikiti.consentBanner', async () => {
	const flushed = [];
	globalThis.window = {
		iikiti: {
			consent: {
				flushPendingBanner: () => flushed.push(true),
			},
		},
	};
	await import('../../plugins/consent-management/assets/consent-banner.js');
	expect(typeof globalThis.window.iikiti.consentBanner.mount).toBe('function');
	expect(flushed).toEqual([true]);
	expect(typeof mount).toBe('function');
	expect(typeof unmount).toBe('function');
});
