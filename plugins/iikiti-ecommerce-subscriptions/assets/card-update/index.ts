/**
 * CSP-safe external card-update client for hosted redirects (Stripe/Adyen/PayPal)
 * and Square Web Payments SDK nonce-to-CreateCard updates.
 *
 * Authenticates against the stateless /api firewall by obtaining a short-lived
 * X-AUTH-TOKEN in module memory via POST /api/auth/session-token.
 */

interface SquareCard {
	attach(selector: string): Promise<void>;
	tokenize(): Promise<{ status: string; token?: string; errors?: Array<{ message?: string }> }>;
}

interface SquarePayments {
	card(): Promise<SquareCard>;
}

interface SquareGlobal {
	payments(applicationId: string, locationId: string): SquarePayments;
}

declare global {
	interface Window {
		Square?: SquareGlobal;
	}
}

let cachedToken: string | null = null;

function setStatus(message: string, isError = false): void {
	const box = document.getElementById('iikiti-card-update-status');
	if (!box) {
		return;
	}
	box.textContent = message;
	box.setAttribute('role', isError ? 'alert' : 'status');
	box.classList.toggle('iikiti-card-update__status--error', isError);
	box.classList.toggle('iikiti-card-update__status--success', !isError && message.length > 0);
}

async function fetchApiToken(): Promise<string> {
	if (cachedToken) {
		return cachedToken;
	}
	const res = await fetch('/api/auth/session-token', {
		method: 'POST',
		credentials: 'same-origin',
		headers: { Accept: 'application/json' },
	});
	if (!res.ok) {
		throw new Error('Please sign in to continue.');
	}
	const data = (await res.json()) as { token?: string };
	if (!data.token) {
		throw new Error('Unable to obtain session token.');
	}
	cachedToken = data.token;
	return cachedToken;
}

async function authedPost(url: string, body: unknown, retried = false): Promise<Response> {
	const token = await fetchApiToken();
	const res = await fetch(url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/json',
			Accept: 'application/json',
			'X-AUTH-TOKEN': token,
		},
		body: JSON.stringify(body),
	});
	if (res.status === 401 && !retried) {
		cachedToken = null;
		return authedPost(url, body, true);
	}
	return res;
}

function wireHostedButton(root: Element): void {
	const subId = root.getAttribute('data-subscription-id') ?? '';
	const btn = root.querySelector('[data-card-update-start]') as HTMLButtonElement | null;
	if (!btn || !/^\d+$/.test(subId)) {
		return;
	}
	btn.addEventListener('click', async () => {
		btn.disabled = true;
		setStatus('Preparing secure payment page...');
		try {
			const res = await authedPost(`/api/ecommerce/v1/account/subscriptions/${subId}/payment-method/update-session`, {});
			const data = (await res.json()) as { mode?: string; redirectUrl?: string; message?: string; error?: string };
			if (res.ok && data.mode === 'hosted' && data.redirectUrl && /^https:\/\//i.test(data.redirectUrl)) {
				window.location.assign(data.redirectUrl);
				return;
			}
			setStatus(data.message ?? data.error ?? 'Unable to open payment page.', true);
		} catch (err) {
			setStatus(err instanceof Error ? err.message : 'Request failed.', true);
		} finally {
			btn.disabled = false;
		}
	});
}

async function wireSquareNonceForm(root: Element): Promise<void> {
	const subId = root.getAttribute('data-subscription-id') ?? '';
	const appId = root.getAttribute('data-application-id') ?? '';
	const locationId = root.getAttribute('data-location-id') ?? '';
	const btn = root.querySelector('[data-card-update-submit]') as HTMLButtonElement | null;
	if (!btn || !/^\d+$/.test(subId) || !appId || !locationId) {
		return;
	}

	if (!window.Square) {
		setStatus('Square payment library failed to load.', true);
		btn.disabled = true;
		return;
	}

	let card: SquareCard;
	try {
		const payments = window.Square.payments(appId, locationId);
		card = await payments.card();
		await card.attach('#iikiti-square-card-container');
	} catch {
		setStatus('Unable to initialize card input.', true);
		btn.disabled = true;
		return;
	}

	btn.addEventListener('click', async () => {
		btn.disabled = true;
		setStatus('Saving payment method...');
		try {
			const tokenResult = await card.tokenize();
			if (tokenResult.status !== 'OK' || !tokenResult.token) {
				const msg = tokenResult.errors?.[0]?.message ?? 'Please check your card details.';
				setStatus(msg, true);
				return;
			}

			const res = await authedPost(`/api/ecommerce/v1/account/subscriptions/${subId}/payment-method/nonce`, {
				nonce: tokenResult.token,
			});
			const data = (await res.json()) as { retryAction?: string; error?: string };
			if (!res.ok) {
				setStatus(data.error ?? 'Unable to save card.', true);
				return;
			}

			if (data.retryAction === 'recovered') {
				setStatus('Payment method updated and subscription restored.');
			} else if (data.retryAction === 'failed_retry_scheduled') {
				setStatus('Card saved, but the payment attempt was declined. We will retry according to your schedule.', true);
			} else if (data.retryAction === 'failed_exhausted' || data.retryAction === 'exhausted') {
				setStatus('Card saved, but the payment attempt was declined. Please contact support or try another card.', true);
			} else {
				setStatus('Payment method updated.');
			}
		} catch (err) {
			setStatus(err instanceof Error ? err.message : 'Request failed.', true);
		} finally {
			btn.disabled = false;
		}
	});
}

function init(): void {
	const hosted = document.querySelector('[data-iikiti-card-update="hosted"]');
	if (hosted) {
		wireHostedButton(hosted);
	}
	const nonce = document.querySelector('[data-iikiti-card-update="nonce"]');
	if (nonce) {
		void wireSquareNonceForm(nonce);
	}
}

if (typeof document !== 'undefined') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
}
