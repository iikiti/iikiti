import type { IikitiClient } from '@iikiti/sdk';
import { verifyIikitiWebhook } from '@iikiti/sdk/webhooks';

const SAFE_COOKIE_NAME = /^[A-Za-z0-9_.-]+$/;
const CONTROL_CHAR = /[\x00-\x1f\x7f]/;
const MAX_WEBHOOK_BODY_BYTES = 262_144; // 256 KiB

export interface NextDraftModeHandlerOptions {
	client: IikitiClient;
	cookieName?: string;
	secure?: boolean;
	enableDraftMode: () => Promise<void> | void;
	allowedRedirectPaths?: (path: string) => boolean;
}

/**
 * Creates a Next.js App Router GET route handler that validates an iikiti
 * signed preview token (`prv_<tokenId>.<expiration>.<hash>`), enables Draft Mode,
 * sets a cross-site-compatible `HttpOnly; SameSite=None; Secure` preview cookie,
 * and performs an open-redirect guarded 302 redirect.
 */
export function createDraftModeHandler(options: NextDraftModeHandlerOptions) {
	const cookieName = options.cookieName ?? 'iikiti_preview_token';
	if (!SAFE_COOKIE_NAME.test(cookieName)) {
		throw new Error('Invalid preview cookieName.');
	}
	const secure = options.secure ?? true;

	return async (request: Request): Promise<Response> => {
		const url = new URL(request.url);
		const token = url.searchParams.get('token');
		const redirectRaw = url.searchParams.get('redirect') ?? '/';
		const safeRedirect =
			redirectRaw.startsWith('/') &&
			!redirectRaw.startsWith('//') &&
			!redirectRaw.includes('\\') &&
			!CONTROL_CHAR.test(redirectRaw) &&
			(!options.allowedRedirectPaths || options.allowedRedirectPaths(redirectRaw))
				? redirectRaw
				: '/';

		if (!token) {
			return new Response('Missing preview token.', { status: 400 });
		}

		try {
			await options.client.getPreviewContent({ token });
		} catch {
			return new Response('Invalid or expired preview token.', { status: 404 });
		}

		await options.enableDraftMode();

		const cookieAttrs = secure
			? `Path=/; HttpOnly; Secure; SameSite=None; Max-Age=900`
			: `Path=/; HttpOnly; SameSite=Lax; Max-Age=900`;

		const headers = new Headers({
			Location: safeRedirect,
			'Cache-Control': 'private, no-store, max-age=0',
			'Referrer-Policy': 'no-referrer',
			'Set-Cookie': `${cookieName}=${encodeURIComponent(token)}; ${cookieAttrs}`,
		});

		return new Response(null, { status: 302, headers });
	};
}

export interface NextRevalidateHandlerOptions {
	secret: string;
	toleranceSeconds?: number;
	maxBodyBytes?: number;
	onEvent: (event: string, payload: Record<string, unknown>) => Promise<void> | void;
}

/**
 * Creates a Next.js App Router POST route handler that verifies iikiti's
 * Standard Webhooks HMAC-SHA256 signature before invoking `onEvent`.
 */
export function createRevalidateHandler(options: NextRevalidateHandlerOptions) {
	const maxBytes = options.maxBodyBytes ?? MAX_WEBHOOK_BODY_BYTES;

	return async (request: Request): Promise<Response> => {
		const declaredLength = Number(request.headers.get('content-length') ?? '0');
		if (Number.isFinite(declaredLength) && declaredLength > maxBytes) {
			return new Response('Webhook payload too large.', { status: 413 });
		}
		const rawBody = await request.text();
		if (new TextEncoder().encode(rawBody).byteLength > maxBytes) {
			return new Response('Webhook payload too large.', { status: 413 });
		}

		const valid = await verifyIikitiWebhook(
			rawBody,
			request.headers,
			options.secret,
			options.toleranceSeconds ?? 300,
		);
		if (!valid) {
			return new Response('Invalid webhook signature.', { status: 401 });
		}

		let payload: Record<string, unknown> = {};
		try {
			payload = JSON.parse(rawBody) as Record<string, unknown>;
		} catch {
			return new Response('Invalid JSON body.', { status: 400 });
		}

		const eventName = request.headers.get('X-Iikiti-Event') ?? String(payload.event ?? '');
		await options.onEvent(eventName, payload);

		return Response.json({ revalidated: true, event: eventName });
	};
}
