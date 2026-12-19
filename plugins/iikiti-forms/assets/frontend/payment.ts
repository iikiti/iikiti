/**
 * Lazy-loaded direct payment widget enhancer for `[data-iikiti-payment-field]`.
 * - Calls `POST /api/forms/public/{slug}/payment-intent` (which does NOT consume the bootstrap jti).
 * - Stores `_iikiti_payment_transaction_id` AND cryptographic `_iikiti_payment_ownership_token`.
 * - For Stripe (`mode: 'client_secret'`), loads Stripe.js, mounts/confirms the Payment Element,
 *   and only returns `true` to submit the form after confirmation succeeds.
 * - Collects multi-value FormData keys as arrays and resets idempotencyKey when payment inputs change.
 */

interface PaymentIntentResponse {
	transactionId?: number;
	ownershipToken?: string;
	session?: {
		mode?: string;
		status?: string;
		clientSecret?: string;
		publishableKey?: string;
		redirectUrl?: string;
		message?: string;
	};
}

let stripeJsPromise: Promise<void> | null = null;

function loadStripeJs(): Promise<void> {
	if (stripeJsPromise) return stripeJsPromise;
	stripeJsPromise = new Promise<void>((resolve, reject) => {
		if ((window as unknown as { Stripe?: unknown }).Stripe) {
			resolve();
			return;
		}
		const s = document.createElement('script');
		s.src = 'https://js.stripe.com/v3/';
		s.async = true;
		s.onload = () => resolve();
		s.onerror = () => reject(new Error('Failed to load Stripe.js'));
		document.head.appendChild(s);
	});
	return stripeJsPromise;
}

function setHidden(form: HTMLFormElement, name: string, value: string): void {
	let input = form.querySelector<HTMLInputElement>(`input[name="${CSS.escape(name)}"]`);
	if (!input) {
		input = document.createElement('input');
		input.type = 'hidden';
		input.name = name;
		form.appendChild(input);
	}
	input.value = value;
}

export function collectFormPayload(form: HTMLFormElement): Record<string, unknown> {
	const formData = new FormData(form);
	const payload: Record<string, unknown> = {};
	formData.forEach((value, rawKey) => {
		if (rawKey.startsWith('_')) return;
		const isArrayKey = rawKey.endsWith('[]');
		const key = isArrayKey ? rawKey.slice(0, -2) : rawKey;
		if (isArrayKey || Object.prototype.hasOwnProperty.call(payload, key)) {
			const existing = payload[key];
			if (Array.isArray(existing)) {
				existing.push(value);
			} else if (existing !== undefined) {
				payload[key] = [existing, value];
			} else {
				payload[key] = [value];
			}
		} else {
			payload[key] = value;
		}
	});
	return payload;
}

function resetPaymentState(form: HTMLFormElement, paymentEl: HTMLElement): void {
	delete paymentEl.dataset.idempotencyKey;
	delete paymentEl.dataset.confirmed;
	setHidden(form, '_iikiti_payment_transaction_id', '');
	setHidden(form, '_iikiti_payment_ownership_token', '');
}

const boundResetListeners = new WeakSet<HTMLElement>();
const activeStripeInstances = new WeakMap<HTMLElement, { stripe: any; elements: any }>();

export async function prepareDirectPayment(
	form: HTMLFormElement,
	slug: string,
	submissionToken: string,
	onError?: (message: string) => void,
): Promise<boolean> {
	const paymentEl = form.querySelector<HTMLElement>('[data-iikiti-payment-field]');
	if (!paymentEl) {
		return true;
	}

	if (!boundResetListeners.has(paymentEl)) {
		boundResetListeners.add(paymentEl);
		paymentEl.addEventListener('change', () => {
			resetPaymentState(form, paymentEl);
		});
	}

	if (paymentEl.dataset.confirmed === 'true') {
		return true;
	}

	const existingTx = form.querySelector<HTMLInputElement>('input[name="_iikiti_payment_transaction_id"]')?.value ?? '';
	const existingOwner = form.querySelector<HTMLInputElement>('input[name="_iikiti_payment_ownership_token"]')?.value ?? '';
	const activeStripe = activeStripeInstances.get(paymentEl);

	// Second submit click after Stripe Payment Element has been mounted: confirm payment now.
	if (existingTx && existingOwner && activeStripe) {
		const { error } = await activeStripe.stripe.confirmPayment({
			elements: activeStripe.elements,
			redirect: 'if_required',
		});
		if (error) {
			onError?.(error.message || 'Payment confirmation failed. Please check your payment details.');
			return false;
		}
		paymentEl.dataset.confirmed = 'true';
		return true;
	}

	const idempotencyKey =
		paymentEl.dataset.idempotencyKey ||
		(typeof crypto !== 'undefined' && crypto.randomUUID ? crypto.randomUUID() : String(Date.now()));
	paymentEl.dataset.idempotencyKey = idempotencyKey;

	const res = await fetch(`/api/forms/public/${encodeURIComponent(slug)}/payment-intent`, {
		method: 'POST',
		headers: {
			Accept: 'application/json',
			'Content-Type': 'application/json',
			'X-Iikiti-Form-Token': submissionToken,
		},
		body: JSON.stringify({
			submissionToken,
			idempotencyKey,
			payload: collectFormPayload(form),
		}),
	});

	if (!res.ok) {
		resetPaymentState(form, paymentEl);
		const errBody = (await res.json().catch(() => ({}))) as { error?: string };
		onError?.(errBody.error || 'Payment could not be initialized. Please check your details and try again.');
		return false;
	}

	const data = (await res.json()) as PaymentIntentResponse;
	if (typeof data.transactionId !== 'number' || typeof data.ownershipToken !== 'string' || !data.ownershipToken) {
		resetPaymentState(form, paymentEl);
		onError?.('Payment session response was incomplete.');
		return false;
	}

	setHidden(form, '_iikiti_payment_transaction_id', String(data.transactionId));
	setHidden(form, '_iikiti_payment_ownership_token', data.ownershipToken);

	const mode = data.session?.mode ?? 'manual';
	if (mode === 'client_secret' && data.session?.clientSecret && data.session?.publishableKey) {
		try {
			await loadStripeJs();
			const stripeFactory = (window as unknown as { Stripe?: (pk: string) => any }).Stripe;
			if (!stripeFactory) {
				onError?.('Stripe payment library failed to initialize.');
				return false;
			}
			const stripe = stripeFactory(data.session.publishableKey);
			const elements = stripe.elements({ clientSecret: data.session.clientSecret });
			let mountEl = paymentEl.querySelector<HTMLElement>('[data-iikiti-stripe-element]');
			if (!mountEl) {
				mountEl = document.createElement('div');
				mountEl.dataset.iikitiStripeElement = '';
				paymentEl.appendChild(mountEl);
			}
			const paymentElement = elements.create('payment');
			paymentElement.mount(mountEl);
			activeStripeInstances.set(paymentEl, { stripe, elements });
			onError?.('Please complete your payment details below and click Submit to finish.');
			return false;
		} catch {
			resetPaymentState(form, paymentEl);
			onError?.('Unable to load payment form. Please try again.');
			return false;
		}
	}

	if (mode === 'redirect' && data.session?.redirectUrl) {
		window.location.assign(data.session.redirectUrl);
		return false;
	}

	// Manual / sandbox mode can proceed directly to submission verification.
	paymentEl.dataset.confirmed = 'true';
	form.dispatchEvent(new CustomEvent('iikiti:form:payment-session-ready', { bubbles: true, detail: data }));

	return true;
}
