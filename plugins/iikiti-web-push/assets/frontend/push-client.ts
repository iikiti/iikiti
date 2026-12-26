export interface PushTopic {
	slug: string;
	name: string;
	description?: string | null;
	consentCategory: 'marketing' | 'functional';
	isDefault: boolean;
}

export interface PushConfig {
	enabled: boolean;
	vapidPublicKey: string | null;
	swUrl: string;
	promptMode: 'manual' | 'soft_banner' | 'floating_bell';
	promptDelaySeconds: number;
	promptTitle: string;
	promptMessage: string;
	topics: PushTopic[];
}

export function urlBase64ToUint8Array(base64String: string): Uint8Array {
	const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
	const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
	const rawData = atob(base64);
	const outputArray = new Uint8Array(rawData.length);
	for (let i = 0; i < rawData.length; ++i) {
		outputArray[i] = rawData.charCodeAt(i);
	}
	return outputArray;
}

export function uint8ArrayToUrlBase64(bytes: Uint8Array): string {
	let binary = '';
	for (let i = 0; i < bytes.byteLength; i++) {
		binary += String.fromCharCode(bytes[i]);
	}
	return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

export function shouldWritePromptState(consentCategories: string[]): boolean {
	return consentCategories.includes('functional');
}

export function isVapidKeyMismatch(existingKeyBase64Url: string | null, serverKeyBase64Url: string | null): boolean {
	if (!existingKeyBase64Url || !serverKeyBase64Url) {
		return false;
	}
	return existingKeyBase64Url !== serverKeyBase64Url;
}

async function fetchConfig(configUrl: string): Promise<PushConfig | null> {
	try {
		const res = await fetch(configUrl, { credentials: 'same-origin' });
		if (!res.ok) return null;
		return (await res.json()) as PushConfig;
	} catch {
		return null;
	}
}

async function getExistingRegistration(_swUrl: string): Promise<ServiceWorkerRegistration | null> {
	if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
		return null;
	}
	try {
		return (await navigator.serviceWorker.getRegistration('/')) ?? null;
	} catch {
		return null;
	}
}

async function ensureRegistration(swUrl: string): Promise<ServiceWorkerRegistration | null> {
	if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
		return null;
	}
	try {
		return await navigator.serviceWorker.register(swUrl || '/sw.js', { scope: '/' });
	} catch {
		return null;
	}
}

async function syncSubscriptionWithServer(
	sub: PushSubscription,
	topics: string[],
	preserveTopics = false
): Promise<Response> {
	const json = sub.toJSON();
	return fetch('/_push/subscribe', {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify({
			endpoint: json.endpoint,
			keys: json.keys,
			topics,
			preserveTopics,
			locale: document.documentElement.lang || undefined,
		}),
	});
}

function renderSoftPrompt(cfg: PushConfig, onAccept: () => void, onDismiss: () => void): void {
	if (document.getElementById('iikiti-web-push-prompt')) return;
	const container = document.createElement('div');
	container.id = 'iikiti-web-push-prompt';
	container.setAttribute('role', 'dialog');
	container.setAttribute('aria-label', cfg.promptTitle);
	container.className = cfg.promptMode === 'floating_bell' ? 'iikiti-push-bell' : 'iikiti-push-banner';

	const titleEl = document.createElement('strong');
	titleEl.textContent = cfg.promptTitle;
	const msgEl = document.createElement('p');
	msgEl.textContent = cfg.promptMessage;

	const acceptBtn = document.createElement('button');
	acceptBtn.type = 'button';
	acceptBtn.textContent = 'Allow Notifications';
	acceptBtn.addEventListener('click', () => {
		container.remove();
		onAccept();
	});

	const dismissBtn = document.createElement('button');
	dismissBtn.type = 'button';
	dismissBtn.textContent = 'Not now';
	dismissBtn.addEventListener('click', () => {
		container.remove();
		onDismiss();
	});

	container.appendChild(titleEl);
	if (cfg.promptMode !== 'floating_bell') {
		container.appendChild(msgEl);
	}
	container.appendChild(acceptBtn);
	container.appendChild(dismissBtn);
	document.body.appendChild(container);
}

function init(): void {
	if (typeof window === 'undefined' || typeof document === 'undefined') return;
	const script = document.currentScript as HTMLScriptElement | null;
	const configUrl = script?.getAttribute('data-config-url') || '/_push/config';
	let cachedConfig: PushConfig | null = null;

	const api = {
		async getState() {
			const cfg = cachedConfig ?? (await fetchConfig(configUrl));
			cachedConfig = cfg;
			if (!cfg || !cfg.enabled) {
				return { enabled: false, permission: 'default', subscribed: false };
			}
			const reg = await getExistingRegistration(cfg.swUrl);
			const sub = reg ? await reg.pushManager.getSubscription() : null;
			return {
				enabled: true,
				permission: typeof Notification !== 'undefined' ? Notification.permission : 'default',
				subscribed: sub !== null,
				topics: cfg.topics,
			};
		},

		async subscribe(topics: string[] = []) {
			const cfg = cachedConfig ?? (await fetchConfig(configUrl));
			cachedConfig = cfg;
			if (!cfg || !cfg.enabled || !cfg.vapidPublicKey) {
				throw new Error('Web Push is not configured for this site.');
			}
			// Must be invoked from a direct user gesture.
			const permission = await Notification.requestPermission();
			if (permission !== 'granted') {
				return { ok: false, reason: 'permission_denied' };
			}
			const reg = await ensureRegistration(cfg.swUrl);
			if (!reg) {
				return { ok: false, reason: 'unsupported' };
			}
			const targetKey = urlBase64ToUint8Array(cfg.vapidPublicKey);
			let sub = await reg.pushManager.getSubscription();
			if (sub && sub.options?.applicationServerKey) {
				const existingKey = uint8ArrayToUrlBase64(new Uint8Array(sub.options.applicationServerKey));
				if (isVapidKeyMismatch(existingKey, cfg.vapidPublicKey)) {
					await sub.unsubscribe();
					sub = null;
				}
			}
			if (!sub) {
				sub = await reg.pushManager.subscribe({
					userVisibleOnly: true,
					applicationServerKey: targetKey,
				});
			}
			const res = await syncSubscriptionWithServer(sub, topics);
			if (res.ok) {
				const body = (await res.json().catch(() => ({}))) as { consentCategories?: string[] };
				if (shouldWritePromptState(body.consentCategories ?? [])) {
					try {
						localStorage.setItem('iikiti_web_push_prompt_state', 'subscribed');
					} catch {
						// ignore storage errors
					}
				}
			}
			return { ok: res.ok, status: res.status };
		},

		async updateTopics(topics: string[]) {
			const cfg = cachedConfig ?? (await fetchConfig(configUrl));
			cachedConfig = cfg;
			if (!cfg || !cfg.enabled) return { ok: false };
			const reg = await getExistingRegistration(cfg.swUrl);
			const sub = reg ? await reg.pushManager.getSubscription() : null;
			if (!sub) return { ok: false };
			const json = sub.toJSON();
			const res = await fetch('/_push/preferences', {
				method: 'PUT',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					endpoint: json.endpoint,
					p256dh: json.keys?.p256dh ?? '',
					topics,
				}),
			});
			return { ok: res.ok, status: res.status };
		},

		async unsubscribe() {
			const cfg = cachedConfig ?? (await fetchConfig(configUrl));
			cachedConfig = cfg;
			if (!cfg) return { ok: false };
			const reg = await getExistingRegistration(cfg.swUrl);
			const sub = reg ? await reg.pushManager.getSubscription() : null;
			if (!sub) return { ok: true };
			const json = sub.toJSON();
			await fetch('/_push/unsubscribe', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					endpoint: json.endpoint,
					p256dh: json.keys?.p256dh ?? '',
				}),
			});
			await sub.unsubscribe();
			return { ok: true };
		},
	};

	(window as unknown as { iikitiWebPush?: typeof api }).iikitiWebPush = api;

	// Only prune revoked consent categories on an EXISTING subscription; never auto-subscribe unselected topics.
	window.addEventListener('iikiti:consent:updated', async () => {
		const cfg = cachedConfig ?? (await fetchConfig(configUrl));
		if (!cfg || !cfg.enabled) return;
		const reg = await getExistingRegistration(cfg.swUrl);
		const sub = reg ? await reg.pushManager.getSubscription() : null;
		if (!sub) return;
		const json = sub.toJSON();
		const res = await fetch('/_push/consent-sync', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({
				endpoint: json.endpoint,
				p256dh: json.keys?.p256dh ?? '',
			}),
		});
		if (res.ok) {
			const data = (await res.json().catch(() => ({}))) as { status?: string };
			if (data.status === 'unsubscribed') {
				await sub.unsubscribe();
			}
		}
	});

	// Passive VAPID key migration for returning visitors + optional gesture-gated soft prompt.
	void (async () => {
		const cfg = cachedConfig ?? (await fetchConfig(configUrl));
		cachedConfig = cfg;
		if (!cfg || !cfg.enabled || !cfg.vapidPublicKey) return;

		if (typeof Notification !== 'undefined' && Notification.permission === 'granted') {
			const reg = await getExistingRegistration(cfg.swUrl);
			const existing = reg ? await reg.pushManager.getSubscription() : null;
			if (existing && existing.options?.applicationServerKey) {
				const currentKey = uint8ArrayToUrlBase64(new Uint8Array(existing.options.applicationServerKey));
				if (isVapidKeyMismatch(currentKey, cfg.vapidPublicKey)) {
					await existing.unsubscribe();
					const migrated = await reg!.pushManager.subscribe({
						userVisibleOnly: true,
						applicationServerKey: urlBase64ToUint8Array(cfg.vapidPublicKey),
					});
					await syncSubscriptionWithServer(migrated, [], true);
				}
			}
			return;
		}

		if (cfg.promptMode !== 'manual' && typeof Notification !== 'undefined' && Notification.permission === 'default') {
			let dismissed = false;
			try {
				dismissed = localStorage.getItem('iikiti_web_push_prompt_state') !== null;
			} catch {
				dismissed = false;
			}
			if (!dismissed) {
				window.setTimeout(() => {
					renderSoftPrompt(
						cfg,
						() => {
							void api.subscribe([]);
						},
						() => {
							try {
								localStorage.setItem('iikiti_web_push_prompt_state', 'dismissed');
							} catch {
								// ignore
							}
						}
					);
				}, Math.max(0, cfg.promptDelaySeconds) * 1000);
			}
		}
	})();
}

init();
