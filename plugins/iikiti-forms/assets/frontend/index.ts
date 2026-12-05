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
const PENDING_ANALYTICS_KEY = 'iikiti_pending_form_analytics';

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
	try {
		const res = await fetch(`/api/forms/public/${encodeURIComponent(slug)}/bootstrap`, {
			headers: { Accept: 'application/json' },
		});
		if (res.ok) {
			bootstrap = (await res.json()) as IikitiFormBootstrap;
			emitFormEvent(form, 'iikiti:form:bootstrap', { bootstrap });
		}
	} catch {
		// Fall back gracefully to native form POST.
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
