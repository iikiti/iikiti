export interface PwaConfig {
	enabled: boolean;
	offlineEnabled: boolean;
	requireFunctionalConsent: boolean;
	consentEnforced: boolean;
	cacheVersion: number;
	swUrl: string;
	promptMode: 'manual' | 'soft_banner' | 'floating_button';
	promptDelaySeconds: number;
	promptTitle: string;
	promptMessage: string;
	iosInstructions: boolean;
}

interface BeforeInstallPromptEvent extends Event {
	prompt(): Promise<void>;
	userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

interface IikitiConsentApi {
	ready?: () => Promise<void>;
	isAllowed?: (category: string) => boolean;
	onChange?: (cb: () => void) => void;
}

const INSTALL_STATE_KEY = 'iikiti_pwa_install_state';

export function isStandalone(): boolean {
	try {
		return (
			window.matchMedia('(display-mode: standalone)').matches ||
			(navigator as Navigator & { standalone?: boolean }).standalone === true
		);
	} catch {
		return false;
	}
}

export function isIosSafari(userAgent?: string, maxTouchPoints?: number): boolean {
	const ua = userAgent ?? (typeof navigator !== 'undefined' ? navigator.userAgent : '');
	const points = maxTouchPoints ?? (typeof navigator !== 'undefined' ? navigator.maxTouchPoints : 0);
	const isIos = /iphone|ipad|ipod/i.test(ua) || (/macintosh/i.test(ua) && points > 1);
	const isSafari = /safari/i.test(ua) && !/crios|fxios|edgios|opios/i.test(ua);
	return isIos && isSafari;
}

export function isSafeConfigUrl(raw: string | null | undefined): string {
	if (!raw || !raw.startsWith('/') || raw.startsWith('//') || raw.includes('\\')) {
		return '/_pwa/config';
	}
	return raw;
}

function getConsentApi(): IikitiConsentApi | undefined {
	return (window as Window & { iikiti?: { consent?: IikitiConsentApi } }).iikiti?.consent;
}

export function isGpcActive(): boolean {
	try {
		return (navigator as Navigator & { globalPrivacyControl?: boolean }).globalPrivacyControl === true;
	} catch {
		return false;
	}
}

export async function resolveFunctionalConsent(cfg: PwaConfig): Promise<boolean> {
	const consent = getConsentApi();
	if (consent) {
		try {
			if (typeof consent.ready === 'function') {
				await consent.ready();
			}
			if (typeof consent.isAllowed === 'function') {
				return consent.isAllowed('functional') === true;
			}
		} catch {
			return false;
		}
	}
	if (isGpcActive()) {
		return false;
	}
	if (!cfg.requireFunctionalConsent || !cfg.consentEnforced) {
		return true;
	}
	return false;
}

export function postToWorker(message: Record<string, unknown>): void {
	if (!('serviceWorker' in navigator)) {
		return;
	}
	const controller = navigator.serviceWorker.controller;
	if (controller) {
		controller.postMessage(message);
		return;
	}
	navigator.serviceWorker.ready
		.then((reg) => {
			if (reg.active) {
				reg.active.postMessage(message);
			}
		})
		.catch(() => {});
}

function isDismissed(consentAllowed: boolean): boolean {
	if (!consentAllowed) {
		return false;
	}
	try {
		const val = localStorage.getItem(INSTALL_STATE_KEY);
		return val === 'dismissed' || val === 'accepted';
	} catch {
		return false;
	}
}

function saveInstallState(state: 'dismissed' | 'accepted', consentAllowed: boolean): void {
	if (!consentAllowed) {
		return;
	}
	try {
		localStorage.setItem(INSTALL_STATE_KEY, state);
	} catch {
		// ignore storage errors
	}
}

function renderPrompt(
	cfg: PwaConfig,
	onPrimaryAction: () => void,
	onDismiss: () => void,
	iosMode: boolean,
	forceBanner: boolean,
): HTMLElement {
	const effectiveMode = forceBanner ? 'soft_banner' : cfg.promptMode;
	const wrapper = document.createElement('div');
	wrapper.className =
		effectiveMode === 'floating_button'
			? 'iikiti-pwa-prompt iikiti-pwa-prompt--floating'
			: 'iikiti-pwa-prompt';

	if (effectiveMode === 'floating_button') {
		wrapper.setAttribute('role', 'region');
		wrapper.setAttribute('aria-label', cfg.promptTitle || 'Install app');

		const btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'iikiti-pwa-prompt__btn iikiti-pwa-prompt__btn--primary iikiti-pwa-prompt__btn--floating';
		btn.textContent = cfg.promptTitle || 'Install app';
		btn.addEventListener('click', onPrimaryAction);

		const closeBtn = document.createElement('button');
		closeBtn.type = 'button';
		closeBtn.className = 'iikiti-pwa-prompt__btn iikiti-pwa-prompt__btn--close';
		closeBtn.setAttribute('aria-label', 'Dismiss install prompt');
		closeBtn.textContent = '×';
		closeBtn.addEventListener('click', onDismiss);

		wrapper.appendChild(btn);
		wrapper.appendChild(closeBtn);
		return wrapper;
	}

	const titleId = 'iikiti-pwa-prompt-title';
	const msgId = 'iikiti-pwa-prompt-message';
	wrapper.setAttribute('role', 'dialog');
	wrapper.setAttribute('aria-modal', 'false');
	wrapper.setAttribute('aria-labelledby', titleId);
	wrapper.setAttribute('aria-describedby', msgId);

	const title = document.createElement('div');
	title.id = titleId;
	title.className = 'iikiti-pwa-prompt__title';
	title.textContent = cfg.promptTitle || 'Install app';

	const msg = document.createElement('p');
	msg.id = msgId;
	msg.className = 'iikiti-pwa-prompt__message';
	msg.textContent = iosMode
		? 'Tap Share, then "Add to Home Screen" to install this site.'
		: cfg.promptMessage || 'Add this site to your home screen for quick access and offline reading.';

	const actions = document.createElement('div');
	actions.className = 'iikiti-pwa-prompt__actions';

	const dismissBtn = document.createElement('button');
	dismissBtn.type = 'button';
	dismissBtn.className = 'iikiti-pwa-prompt__btn iikiti-pwa-prompt__btn--secondary';
	dismissBtn.textContent = 'Not now';
	dismissBtn.addEventListener('click', onDismiss);
	actions.appendChild(dismissBtn);

	if (!iosMode) {
		const installBtn = document.createElement('button');
		installBtn.type = 'button';
		installBtn.className = 'iikiti-pwa-prompt__btn iikiti-pwa-prompt__btn--primary';
		installBtn.textContent = 'Install';
		installBtn.addEventListener('click', onPrimaryAction);
		actions.appendChild(installBtn);
	}

	wrapper.appendChild(title);
	wrapper.appendChild(msg);
	wrapper.appendChild(actions);

	return wrapper;
}

async function init(): Promise<void> {
	const current = document.currentScript as HTMLScriptElement | null;
	const rawConfigUrl =
		current?.getAttribute('data-config-url') ??
		document.querySelector<HTMLScriptElement>('script[src*="/iikiti-pwa/dist/pwa-client.js"]')?.getAttribute('data-config-url');
	const configUrl = isSafeConfigUrl(rawConfigUrl);

	let cfg: PwaConfig;
	try {
		const res = await fetch(configUrl, { credentials: 'same-origin' });
		if (!res.ok) {
			return;
		}
		cfg = (await res.json()) as PwaConfig;
	} catch {
		return;
	}
	if (!cfg.enabled) {
		return;
	}

	if ('serviceWorker' in navigator) {
		try {
			await navigator.serviceWorker.register(cfg.swUrl || '/sw.js', { scope: '/' });
		} catch {
			// ignore registration failure
		}
	}

	let consentAllowed = await resolveFunctionalConsent(cfg);
	postToWorker({ type: 'iikiti-pwa:consent', granted: consentAllowed });

	const syncConsent = async () => {
		consentAllowed = await resolveFunctionalConsent(cfg);
		postToWorker({ type: 'iikiti-pwa:consent', granted: consentAllowed });
	};

	const consentApi = getConsentApi();
	if (consentApi && typeof consentApi.onChange === 'function') {
		consentApi.onChange(() => {
			void syncConsent();
		});
	}
	window.addEventListener('iikiti:consent-ready', () => void syncConsent());
	window.addEventListener('iikiti:consent-revoked', () => {
		consentAllowed = false;
		postToWorker({ type: 'iikiti-pwa:consent', granted: false });
	});

	// Purge runtime caches on explicit logout navigation/event.
	window.addEventListener('iikiti:auth:logout', () => postToWorker({ type: 'iikiti-pwa:purge' }));
	document.addEventListener('click', (ev) => {
		const target = ev.target as HTMLElement | null;
		const anchor = target?.closest?.('a[href]') as HTMLAnchorElement | null;
		if (anchor && anchor.getAttribute('href')?.startsWith('/logout')) {
			postToWorker({ type: 'iikiti-pwa:purge' });
		}
	});
	document.addEventListener('submit', (ev) => {
		const form = ev.target as HTMLFormElement | null;
		if (form && form.getAttribute('action')?.startsWith('/logout')) {
			postToWorker({ type: 'iikiti-pwa:purge' });
		}
	});

	let deferredPrompt: BeforeInstallPromptEvent | null = null;
	let promptEl: HTMLElement | null = null;
	let previousFocus: HTMLElement | null = null;
	let sessionDismissed = false;

	const onEscape = (ev: KeyboardEvent) => {
		if (ev.key === 'Escape' && promptEl) {
			dismissPrompt();
		}
	};

	const removePrompt = (restoreFocus: boolean) => {
		document.removeEventListener('keydown', onEscape);
		if (promptEl) {
			const hadFocus = promptEl.contains(document.activeElement);
			if (promptEl.parentNode) {
				promptEl.parentNode.removeChild(promptEl);
			}
			promptEl = null;
			if (restoreFocus && hadFocus && previousFocus && previousFocus.isConnected) {
				previousFocus.focus();
			}
		}
		previousFocus = null;
	};

	const dismissPrompt = () => {
		sessionDismissed = true;
		removePrompt(true);
		saveInstallState('dismissed', consentAllowed);
	};

	const promptInstall = async (): Promise<'accepted' | 'dismissed' | 'unavailable'> => {
		if (!deferredPrompt) {
			return 'unavailable';
		}
		try {
			await deferredPrompt.prompt();
			const choice = await deferredPrompt.userChoice;
			deferredPrompt = null;
			removePrompt(true);
			saveInstallState(choice.outcome, consentAllowed);
			return choice.outcome;
		} catch {
			return 'unavailable';
		}
	};

	(
		window as Window & {
			iikitiPwa?: { promptInstall: typeof promptInstall; isInstallable: () => boolean; purgeCaches: () => void };
		}
	).iikitiPwa = {
		promptInstall,
		isInstallable: () => deferredPrompt !== null,
		purgeCaches: () => postToWorker({ type: 'iikiti-pwa:purge' }),
	};

	window.addEventListener('appinstalled', () => {
		deferredPrompt = null;
		removePrompt(false);
		saveInstallState('accepted', consentAllowed);
	});

	const showPrompt = (iosMode: boolean, forceBanner = false) => {
		if (isStandalone() || sessionDismissed || isDismissed(consentAllowed)) {
			return;
		}
		if (promptEl) {
			removePrompt(false);
		}
		previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
		promptEl = renderPrompt(
			cfg,
			() => {
				if (iosMode && !forceBanner) {
					showPrompt(true, true);
					return;
				}
				void promptInstall();
			},
			dismissPrompt,
			iosMode,
			forceBanner,
		);
		document.body.appendChild(promptEl);
		document.addEventListener('keydown', onEscape);
	};

	const schedulePrompt = (iosMode: boolean) => {
		if (cfg.promptMode === 'manual' || isStandalone() || sessionDismissed || isDismissed(consentAllowed) || promptEl) {
			return;
		}
		const delay = Math.max(0, Math.min(300, cfg.promptDelaySeconds || 0)) * 1000;
		window.setTimeout(() => showPrompt(iosMode, false), delay);
	};

	window.addEventListener('beforeinstallprompt', (event) => {
		event.preventDefault();
		deferredPrompt = event as BeforeInstallPromptEvent;
		schedulePrompt(false);
	});

	if (cfg.iosInstructions && isIosSafari() && !isStandalone()) {
		schedulePrompt(true);
	}
}

if (typeof window !== 'undefined' && typeof document !== 'undefined') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => void init());
	} else {
		void init();
	}
}
