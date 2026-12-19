import type { IikitiClient } from '@iikiti/sdk';

export interface SvelteKitPreviewOptions {
	client: IikitiClient;
	cookieName?: string;
	secure?: boolean;
	allowedRedirectPaths?: (path: string) => boolean;
}

const SAFE_COOKIE_NAME = /^[A-Za-z0-9_.-]+$/;
const CONTROL_CHAR = /[\x00-\x1f\x7f]/;

/**
 * Creates a SvelteKit `+server.ts` GET handler that validates an iikiti signed
 * preview token (`prv_<tokenId>.<expiration>.<hash>`), sets an
 * `HttpOnly; SameSite=None; Secure` preview cookie for Studio iframe embedding,
 * and performs an open-redirect-guarded 302 redirect.
 */
export function createPreviewHandler(options: SvelteKitPreviewOptions) {
	const cookieName = options.cookieName ?? 'iikiti_preview_token';
	if (!SAFE_COOKIE_NAME.test(cookieName)) {
		throw new Error('Invalid preview cookieName.');
	}
	const secure = options.secure ?? true;

	return async (event: { url: URL; cookies: { set: (name: string, value: string, opts: Record<string, unknown>) => void } }): Promise<Response> => {
		const token = event.url.searchParams.get('token');
		const redirectRaw = event.url.searchParams.get('redirect') ?? '/';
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

		event.cookies.set(cookieName, token, {
			path: '/',
			httpOnly: true,
			secure,
			sameSite: secure ? 'none' : 'lax',
			maxAge: 900,
		});

		return new Response(null, {
			status: 302,
			headers: {
				Location: safeRedirect,
				'Cache-Control': 'private, no-store, max-age=0',
				'Referrer-Policy': 'no-referrer',
			},
		});
	};
}
