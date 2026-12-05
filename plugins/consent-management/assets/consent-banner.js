import { mount, unmount } from 'svelte';
import ConsentBanner from './svelte/consent/ConsentBanner.svelte';

let activeInstance = null;

if (typeof window !== 'undefined') {
	window.iikiti = window.iikiti || {};
	window.iikiti.consentBanner = {
		mount(target, api, mode = 'banner') {
			if (activeInstance) {
				try {
					unmount(activeInstance);
				} catch {
					// ignore
				}
				activeInstance = null;
			}
			activeInstance = mount(ConsentBanner, {
				target,
				props: { api, mode },
			});
			return activeInstance;
		},
	};
	// Resolve module-load race if consent-manager already called showBanner().
	window.iikiti.consent?.flushPendingBanner?.();
}
