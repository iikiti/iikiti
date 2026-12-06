/**
 * Multi-instance isolated, accessible progressive-enhancement runtime for [data-iikiti-form] forms.
 * - Uses fetch/AJAX by default (unless `data-iikiti-ajax="false"`).
 * - Guarantees analytics events flush prior to redirects via `waitUntil()` (750ms cap) +
 *   deduplicated `sessionStorage` post-redirect fallback (`iikiti_pending_form_analytics`).
 */
export interface IikitiFormBootstrap {
	formSlug: string;
	formType: string;
	ajaxEnabled?: boolean;
	submissionToken: string;
	challenges?: Array<Record<string, unknown>>;
	extensions?: Record<string, unknown>;
}

const initializedForms = new WeakSet<HTMLFormElement>();
const loadedScripts = new Map<string, Promise<void>>();
const PENDING_ANALYTICS_KEY = 'iikiti_pending_form_analytics';

interface CaptchaChallengeDescriptor {
	provider?: string;
	siteKey?: string;
	scriptUrl?: string;
	responseField?: string;
	theme?: string;
	action?: string;
}

function loadExternalScript(src: string): Promise<void> {
	const existing = loadedScripts.get(src);
	if (existing) {
		return existing;
	}
	const promise = new Promise<void>((resolve, reject) => {
		const script = document.createElement('script');
		script.src = src;
		script.async = true;
		script.defer = true;
		script.onload = () => resolve();
		script.onerror = () => reject(new Error(`Failed to load script: ${src}`));
		document.head.appendChild(script);
	});
	loadedScripts.set(src, promise);
	return promise;
}

function ensureHiddenInput(form: HTMLFormElement, name: string): HTMLInputElement {
	let input = form.querySelector<HTMLInputElement>(`input[name="${CSS.escape(name)}"]`);
	if (!input) {
		input = document.createElement('input');
		input.type = 'hidden';
		input.name = name;
		form.appendChild(input);
	}
	return input;
}

async function mountCaptchaChallenges(
	form: HTMLFormElement,
	challenges: Array<Record<string, unknown>> | undefined,
): Promise<() => Promise<void>> {
	const mountEl = form.querySelector<HTMLElement>('[data-iikiti-captcha-mount]');
	if (!mountEl || !Array.isArray(challenges) || challenges.length === 0) {
		return async () => {};
	}

	const preSubmitHooks: Array<() => Promise<void>> = [];

	for (const raw of challenges) {
		const challenge = raw as CaptchaChallengeDescriptor;
		const provider = challenge.provider || '';
		const siteKey = challenge.siteKey || '';
		const scriptUrl = challenge.scriptUrl || '';
		const responseField = challenge.responseField || '';
		if (!provider || !siteKey || !scriptUrl || !responseField) {
			continue;
		}

		const responseInput = ensureHiddenInput(form, responseField);
		const widgetContainer = document.createElement('div');
		widgetContainer.className = 'ik-captcha-widget';
		widgetContainer.dataset.iikitiCaptchaProvider = provider;
		mountEl.appendChild(widgetContainer);

		try {
			await loadExternalScript(scriptUrl);
			const w = window as unknown as Record<string, any>;

			if (provider === 'recaptcha_v2' && w.grecaptcha?.ready) {
				w.grecaptcha.ready(() => {
					const widgetId = w.grecaptcha.render(widgetContainer, {
						sitekey: siteKey,
						theme: challenge.theme || 'light',
						callback: (token: string) => {
							responseInput.value = token;
						},
						'expired-callback': () => {
							responseInput.value = '';
						},
					});
					const resetWidget = () => {
						responseInput.value = '';
						w.grecaptcha?.reset?.(widgetId);
					};
					form.addEventListener('iikiti:form:submit-failed', resetWidget);
					form.addEventListener('iikiti:form:submit-success', resetWidget);
				});
			} else if (provider === 'recaptcha_v3' && w.grecaptcha?.execute) {
				const action = challenge.action || 'form_submit';
				preSubmitHooks.push(async () => {
					await new Promise<void>((resolve) => {
						w.grecaptcha.ready(() => {
							w.grecaptcha.execute(siteKey, { action })
								.then((token: string) => {
									responseInput.value = token;
									resolve();
								})
								.catch(() => resolve());
						});
					});
				});
			} else if (provider === 'turnstile' && w.turnstile?.render) {
				const widgetId = w.turnstile.render(widgetContainer, {
					sitekey: siteKey,
					theme: challenge.theme || 'auto',
					callback: (token: string) => {
						responseInput.value = token;
					},
					'expired-callback': () => {
						responseInput.value = '';
					},
				});
				const resetWidget = () => {
					responseInput.value = '';
					w.turnstile?.reset?.(widgetId);
				};
				form.addEventListener('iikiti:form:submit-failed', resetWidget);
				form.addEventListener('iikiti:form:submit-success', resetWidget);
			} else if (provider === 'hcaptcha' && w.hcaptcha?.render) {
				const widgetId = w.hcaptcha.render(widgetContainer, {
					sitekey: siteKey,
					theme: challenge.theme || 'light',
					callback: (token: string) => {
						responseInput.value = token;
					},
					'expired-callback': () => {
						responseInput.value = '';
					},
				});
				const resetWidget = () => {
					responseInput.value = '';
					w.hcaptcha?.reset?.(widgetId);
				};
				form.addEventListener('iikiti:form:submit-failed', resetWidget);
				form.addEventListener('iikiti:form:submit-success', resetWidget);
			}

			emitFormEvent(form, 'iikiti:form:captcha-ready', { provider });
		} catch (error) {
			emitFormEvent(form, 'iikiti:form:captcha-error', {
				provider,
				message: error instanceof Error ? error.message : 'CAPTCHA failed to load.',
			});
		}
	}

	return async () => {
		for (const hook of preSubmitHooks) {
			await hook();
		}
	};
}

function emitFormEvent(form: HTMLFormElement, name: string, detail: Record<string, unknown> = {}): void {
	form.dispatchEvent(new CustomEvent(name, {
		bubbles: true,
		detail: {
			formSlug: form.dataset.iikitiForm || '',
			instanceId: form.dataset.iikitiFormInstance || '',
			...detail,
		},
	}));
}

function writePendingRedirectEvent(formSlug: string, submissionId: unknown): string {
	const eventId = `ev_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
	try {
		sessionStorage.setItem(PENDING_ANALYTICS_KEY, JSON.stringify({
			eventId,
			formSlug,
			submissionId,
			expiresAt: Date.now() + 60_000,
		}));
	} catch {
		// Ignore storage quota / privacy mode errors.
	}
	return eventId;
}

function clearPendingRedirectEvent(eventId: string): void {
	try {
		const raw = sessionStorage.getItem(PENDING_ANALYTICS_KEY);
		if (!raw) return;
		const parsed = JSON.parse(raw) as { eventId?: string };
		if (parsed.eventId === eventId) {
			sessionStorage.removeItem(PENDING_ANALYTICS_KEY);
		}
	} catch {
		// Ignore.
	}
}

async function enhanceForm(form: HTMLFormElement): Promise<void> {
	if (initializedForms.has(form)) {
		return;
	}
	initializedForms.add(form);

	const slug = form.dataset.iikitiForm || '';
	if (!slug) {
		return;
	}

	let started = false;
	const onFirstInput = () => {
		if (!started) {
			started = true;
			emitFormEvent(form, 'iikiti:form:start');
		}
	};
	form.addEventListener('input', onFirstInput, { once: true });
	form.addEventListener('change', onFirstInput, { once: true });

	let bootstrap: IikitiFormBootstrap | null = null;
	const rawBootstrapUrl = form.dataset.iikitiBootstrapUrl || '';
	const bootstrapUrl = rawBootstrapUrl.startsWith('/') && !rawBootstrapUrl.startsWith('//')
		? rawBootstrapUrl
		: `/api/forms/public/${encodeURIComponent(slug)}/bootstrap`;
	try {
		const res = await fetch(bootstrapUrl, {
			headers: { Accept: 'application/json' },
		});
		if (res.ok) {
			bootstrap = (await res.json()) as IikitiFormBootstrap;
			const tokenInput = form.querySelector<HTMLInputElement>('input[name="_iikiti_form_token"]');
			if (tokenInput && bootstrap.submissionToken) {
				tokenInput.value = bootstrap.submissionToken;
			}
			emitFormEvent(form, 'iikiti:form:bootstrap', { bootstrap });
		}
	} catch {
		// Fall back gracefully to native form POST.
	}

	const prepareCaptcha = await mountCaptchaChallenges(form, bootstrap?.challenges);
	(form as unknown as { __iikitiPrepareCaptcha?: () => Promise<void> }).__iikitiPrepareCaptcha = prepareCaptcha;

	// Custom-managed programmatic forms (e.g. iikiti-comments with Tiptap + X-AUTH-TOKEN)
	// own their own submit handler; stop here after bootstrap & CAPTCHA mounting.
	if (form.dataset.iikitiFormManaged === 'custom') {
		return;
	}

	const ajaxDisabled = form.dataset.iikitiAjax === 'false' || bootstrap?.ajaxEnabled === false;
	if (ajaxDisabled) {
		form.addEventListener('submit', () => {
			emitFormEvent(form, 'iikiti:form:submit-attempt');
			writePendingRedirectEvent(slug, null);
		});
		return;
	}

	form.addEventListener('submit', async (event) => {
		event.preventDefault();
		emitFormEvent(form, 'iikiti:form:submit-attempt');
		await prepareCaptcha();

		const statusEl = form.querySelector<HTMLElement>('[data-iikiti-form-status]');
		const formData = new FormData(form);
		if (bootstrap?.submissionToken) {
			formData.set('_iikiti_form_token', bootstrap.submissionToken);
		}
		formData.set('_iikiti_page_url', window.location.href);

		// Attach marketing attribution if iikiti-marketing-attribution is active.
		const iikitiGlobal = (window as unknown as { iikiti?: { attribution?: { get?: () => unknown } } }).iikiti;
		const attribution = iikitiGlobal?.attribution?.get?.();
		if (attribution) {
			formData.set('_iikiti_attribution', JSON.stringify(attribution));
		}

		try {
			const res = await fetch(form.action || `/api/forms/submit/${encodeURIComponent(slug)}`, {
				method: 'POST',
				headers: { Accept: 'application/json' },
				body: formData,
			});
			const data = (await res.json()) as Record<string, unknown>;
			if (!res.ok || data.ok === false) {
				emitFormEvent(form, 'iikiti:form:submit-failed', { status: res.status, errors: data.errors || null });
				if (statusEl) {
					statusEl.setAttribute('role', 'alert');
					statusEl.textContent = typeof data.error === 'string' ? data.error : 'Please check the highlighted fields and try again.';
				}
				return;
			}

			const confirmation = (data.confirmation || {}) as Record<string, unknown>;
			const willRedirect = confirmation.mode === 'redirect' && typeof confirmation.redirectUrl === 'string' && confirmation.redirectUrl !== '';
			const pendingPromises: Promise<unknown>[] = [];
			const pendingEventId = willRedirect ? writePendingRedirectEvent(slug, data.submissionId ?? null) : null;

			emitFormEvent(form, 'iikiti:form:submit-success', {
				submissionId: data.submissionId ?? null,
				willRedirect,
				waitUntil: (p: Promise<unknown>) => pendingPromises.push(p),
			});

			if (willRedirect) {
				if (pendingPromises.length > 0) {
					await Promise.race([
						Promise.allSettled(pendingPromises).then(() => {
							if (pendingEventId) clearPendingRedirectEvent(pendingEventId);
						}),
						new Promise((resolve) => setTimeout(resolve, 750)),
					]);
				}
				const targetUrl = String(confirmation.redirectUrl ?? '').trim();
				const isSafeRedirect =
					(targetUrl.startsWith('/') && !targetUrl.startsWith('//') && !targetUrl.includes('\\')) ||
					/^https?:\/\//i.test(targetUrl);
				if (isSafeRedirect) {
					window.location.assign(targetUrl);
				}
				return;
			}

			if (statusEl) {
				statusEl.setAttribute('role', 'status');
				statusEl.textContent = typeof confirmation.message === 'string' ? confirmation.message : 'Thank you for your submission.';
			}
			form.reset();
		} catch {
			emitFormEvent(form, 'iikiti:form:submit-failed', { status: 0 });
			if (statusEl) {
				statusEl.setAttribute('role', 'alert');
				statusEl.textContent = 'A network error occurred. Please try again.';
			}
		}
	});
}

export function initIikitiForms(root: ParentNode = document): void {
	root.querySelectorAll<HTMLFormElement>('form[data-iikiti-form]').forEach((form) => {
		void enhanceForm(form);
	});
}

if (typeof document !== 'undefined') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => initIikitiForms());
	} else {
		initIikitiForms();
	}
}
