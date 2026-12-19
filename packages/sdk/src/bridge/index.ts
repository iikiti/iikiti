import type { DeliveryAsset, DeliveryBlock, DeliveryContent } from '../types.ts';

export const BRIDGE_PROTOCOL = 'iikiti.bridge.v1' as const;

export type BridgeMode = 'edit' | 'preview';

export interface BridgeEnvelope<TType extends string = string, TPayload = unknown> {
	protocol: typeof BRIDGE_PROTOCOL;
	sessionNonce: string;
	type: TType;
	payload: TPayload;
}

export interface BridgeContentUpdatePayload {
	content: DeliveryContent;
	assets?: Record<string, DeliveryAsset>;
}

export interface VisualEditingBridgeOptions {
	allowedOrigin: string;
	path?: string;
	locale?: string | null;
	sdkVersion?: string;
	onContentUpdate?: (payload: BridgeContentUpdatePayload) => void;
	onBlockHighlight?: (blockId: string | null) => void;
	onScrollTo?: (blockId: string) => void;
	onModeChange?: (mode: BridgeMode) => void;
}

export interface VisualEditingBridge {
	readonly active: boolean;
	readonly mode: BridgeMode;
	selectBlock(blockId: string, region?: string, fieldKey?: string): void;
	hoverBlock(blockId: string | null, region?: string): void;
	notifyRouteChange(path: string, locale?: string | null): void;
	destroy(): void;
}

export interface EditAttributeOptions {
	region?: string;
	fieldKey?: string;
	enabled?: boolean;
}

/**
 * Returns `data-iikiti-*` attributes only when visual editing is enabled.
 * Returns `{}` in production/static builds for zero HTML footprint.
 */
export function getEditAttributes(
	block: Pick<DeliveryBlock, 'id' | 'type'>,
	options: EditAttributeOptions = {},
): Record<string, string> {
	if (!options.enabled || !block.id) return {};
	const attrs: Record<string, string> = {
		'data-iikiti-block-id': block.id,
		'data-iikiti-block-type': block.type,
	};
	if (options.region) attrs['data-iikiti-region'] = options.region;
	if (options.fieldKey) attrs['data-iikiti-field'] = options.fieldKey;
	return attrs;
}

/**
 * Connects a headless preview page running inside iikiti Studio's sandboxed iframe
 * using strict origin and per-session nonce verification.
 */
export function createVisualEditingBridge(options: VisualEditingBridgeOptions): VisualEditingBridge {
	const hasWindow = typeof window !== 'undefined';
	const isFramed = hasWindow && window.self !== window.top;
	let allowedOrigin = '';
	try {
		const parsed = new URL(options.allowedOrigin);
		if (parsed.protocol === 'https:' || parsed.protocol === 'http:') {
			allowedOrigin = parsed.origin;
		}
	} catch {
		allowedOrigin = '';
	}
	let sessionNonce = '';
	let mode: BridgeMode = 'preview';
	let active = false;

	const post = (type: string, payload: unknown): void => {
		if (!isFramed || !allowedOrigin) return;
		window.parent.postMessage(
			{ protocol: BRIDGE_PROTOCOL, sessionNonce, type, payload },
			allowedOrigin,
		);
	};

	const onMessage = (event: MessageEvent): void => {
		if (!allowedOrigin || event.origin !== allowedOrigin) return;
		if (event.source !== window.parent) return;
		const data = event.data as BridgeEnvelope | null;
		if (!data || data.protocol !== BRIDGE_PROTOCOL) return;

		if (data.type === 'bridge:init') {
			const payload = data.payload as { sessionNonce?: string; mode?: BridgeMode } | null;
			if (!payload?.sessionNonce || typeof payload.sessionNonce !== 'string') return;
			// Once active, only accept mode updates matching the established sessionNonce.
			if (active && payload.sessionNonce !== sessionNonce) return;
			sessionNonce = payload.sessionNonce;
			mode = payload.mode === 'edit' ? 'edit' : 'preview';
			active = true;
			options.onModeChange?.(mode);
			return;
		}

		if (!sessionNonce || data.sessionNonce !== sessionNonce) return;

		switch (data.type) {
			case 'bridge:content:update': {
				const payload = data.payload as BridgeContentUpdatePayload | null;
				if (payload?.content) options.onContentUpdate?.(payload);
				break;
			}
			case 'bridge:block:highlight': {
				const payload = data.payload as { blockId?: string | null } | null;
				options.onBlockHighlight?.(payload?.blockId ?? null);
				break;
			}
			case 'bridge:scroll:to': {
				const payload = data.payload as { blockId?: string } | null;
				if (payload?.blockId) {
					if (options.onScrollTo) {
						options.onScrollTo(payload.blockId);
					} else {
						const escaped = typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
							? CSS.escape(payload.blockId)
							: payload.blockId.replace(/["\\]/g, '\\$&');
						document.querySelector(`[data-iikiti-block-id="${escaped}"]`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
					}
				}
				break;
			}
		}
	};

	if (isFramed) {
		window.addEventListener('message', onMessage);
		post('bridge:ready', {
			path: options.path ?? window.location.pathname,
			locale: options.locale ?? null,
			sdkVersion: options.sdkVersion ?? '0.1.0',
		});
	}

	return {
		get active() {
			return active;
		},
		get mode() {
			return mode;
		},
		selectBlock(blockId: string, region?: string, fieldKey?: string) {
			post('bridge:block:select', { blockId, region, fieldKey });
		},
		hoverBlock(blockId: string | null, region?: string) {
			post('bridge:block:hover', { blockId, region });
		},
		notifyRouteChange(path: string, locale?: string | null) {
			post('bridge:route:change', { path, locale: locale ?? null });
		},
		destroy() {
			if (isFramed) {
				window.removeEventListener('message', onMessage);
			}
		},
	};
}

export interface StandaloneOverlayOptions {
	cmsOrigin: string;
	path?: string;
}

/**
 * Fallback visual editing overlay for standalone tabs (`window.self === window.top`).
 * Renders an isolated Shadow DOM toolbar and deep-links clicked blocks back to
 * `${cmsOrigin}/{path}?edit#block-{blockId}`.
 */
export function mountStandaloneOverlay(options: StandaloneOverlayOptions): () => void {
	if (typeof window === 'undefined' || typeof document === 'undefined') return () => {};
	if (window.self !== window.top) return () => {};

	let parsedOrigin: string;
	try {
		const url = new URL(options.cmsOrigin);
		if (url.protocol !== 'https:' && url.protocol !== 'http:') return () => {};
		parsedOrigin = url.origin;
	} catch {
		return () => {};
	}

	const host = document.createElement('div');
	host.setAttribute('data-iikiti-standalone-overlay', 'true');
	const shadow = host.attachShadow({ mode: 'open' });
	const style = document.createElement('style');
	style.textContent = `
		.bar {
			position: fixed; bottom: 16px; right: 16px; z-index: 2147483647;
			display: flex; align-items: center; gap: 10px;
			padding: 8px 14px; border-radius: 999px;
			background: #1f1e1a; color: #f9f7f2;
			font: 600 13px/1.2 system-ui, -apple-system, sans-serif;
			box-shadow: 0 8px 24px rgba(0,0,0,0.28);
		}
		.bar a {
			color: #f4b183; text-decoration: none;
		}
	`;
	const bar = document.createElement('div');
	bar.className = 'bar';
	const label = document.createElement('span');
	label.textContent = 'iikiti Preview Mode';
	const editLink = document.createElement('a');
	const currentPath = (options.path ?? window.location.pathname).replace(/^\/+/, '');
	editLink.href = `${parsedOrigin}/${currentPath}?edit`;
	editLink.textContent = 'Open in Studio →';
	bar.append(label, editLink);
	shadow.append(style, bar);
	document.body.appendChild(host);

	const onClick = (event: MouseEvent): void => {
		const target = event.target as HTMLElement | null;
		const blockEl = target?.closest?.('[data-iikiti-block-id]') as HTMLElement | null;
		if (!blockEl) return;
		const blockId = blockEl.getAttribute('data-iikiti-block-id');
		if (!blockId) return;
		event.preventDefault();
		event.stopPropagation();
		window.location.href = `${parsedOrigin}/${currentPath}?edit#block-${encodeURIComponent(blockId)}`;
	};

	document.addEventListener('click', onClick, true);

	return () => {
		document.removeEventListener('click', onClick, true);
		host.remove();
	};
}
