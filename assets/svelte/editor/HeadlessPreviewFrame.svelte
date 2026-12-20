<script lang="ts">
	import { onDestroy, onMount } from 'svelte';
	import { get } from 'svelte/store';
	import DOMPurify from 'dompurify';
	import { selected, select, tree } from './state';

	const PROTOCOL = 'iikiti.bridge.v1';

	export interface Props {
		previewUrl: string;
		allowedOrigin: string;
		contentId?: string;
		locale?: string;
		mode?: 'edit' | 'preview';
	}

	let {
		previewUrl,
		allowedOrigin,
		contentId = '',
		locale = '',
		mode = 'edit',
	}: Props = $props();

	let iframeEl = $state<HTMLIFrameElement | null>(null);
	let connected = $state(false);
	let sessionNonce = '';
	let debounceTimer: ReturnType<typeof setTimeout> | null = null;
	let unsubscribeTree: (() => void) | null = null;
	let unsubscribeSelected: (() => void) | null = null;

	function generateNonce(): string {
		const bytes = new Uint8Array(16);
		crypto.getRandomValues(bytes);
		return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
	}

	function postToFrame(type: string, payload: unknown): void {
		const win = iframeEl?.contentWindow;
		if (!win || !allowedOrigin || !sessionNonce) return;
		win.postMessage({ protocol: PROTOCOL, sessionNonce, type, payload }, allowedOrigin);
	}

	function stripUnderscoreKeys(value: unknown): unknown {
		if (Array.isArray(value)) return value.map(stripUnderscoreKeys);
		if (!value || typeof value !== 'object') return value;
		const clean: Record<string, unknown> = {};
		for (const [k, v] of Object.entries(value as Record<string, unknown>)) {
			if (k.startsWith('_')) continue;
			clean[k] = stripUnderscoreKeys(v);
		}
		return clean;
	}

	function normalizeNodeForPreview(node: Record<string, unknown>): Record<string, unknown> {
		const type = typeof node.type === 'string' ? node.type : '';
		const rawContent = (node.content && typeof node.content === 'object') ? node.content : {};
		const sanitizedContent = stripUnderscoreKeys(rawContent) as Record<string, unknown>;
		if (type === 'text' && typeof sanitizedContent.content === 'string') {
			sanitizedContent.content = DOMPurify.sanitize(sanitizedContent.content);
		}

		const style = (node.style && typeof node.style === 'object') ? stripUnderscoreKeys(node.style) : undefined;
		const element = (node.element && typeof node.element === 'object') ? stripUnderscoreKeys(node.element) : undefined;
		const rawChildren = Array.isArray(node.children) ? node.children : undefined;

		const clean: Record<string, unknown> = {
			id: typeof node.id === 'string' ? node.id : null,
			type,
			props: sanitizedContent,
		};
		if (style) clean.style = style;
		if (element) clean.element = element;
		if (rawChildren) {
			clean.children = rawChildren
				.filter((child): child is Record<string, unknown> => !!child && typeof child === 'object')
				.map(normalizeNodeForPreview);
		}
		return clean;
	}

	function pushTreeUpdate(currentTree: unknown): void {
		if (!connected || !currentTree || typeof currentTree !== 'object') return;
		const regions: Record<string, Array<Record<string, unknown>>> = {};
		const flatBlocks: Array<Record<string, unknown>> = [];

		for (const [regionName, nodes] of Object.entries(currentTree as Record<string, unknown>)) {
			if (!Array.isArray(nodes)) continue;
			const normalized = nodes
				.filter((n): n is Record<string, unknown> => !!n && typeof n === 'object')
				.map(normalizeNodeForPreview);
			regions[regionName] = normalized;
			flatBlocks.push(...normalized);
		}

		postToFrame('bridge:content:update', {
			content: {
				id: contentId,
				locale: locale || null,
				blocks: flatBlocks,
				regions,
			},
		});
	}

	function onMessage(event: MessageEvent): void {
		if (event.origin !== allowedOrigin) return;
		if (!iframeEl?.contentWindow || event.source !== iframeEl.contentWindow) return;
		const data = event.data as Record<string, unknown> | null;
		if (!data || data.protocol !== PROTOCOL) return;

		const type = data.type;
		if (type === 'bridge:ready') {
			sessionNonce = generateNonce();
			connected = true;
			const fontsStylesheetHref = (globalThis as any).window?.iikiti?.config?.fonts?.stylesheetHref ?? null;
			postToFrame('bridge:init', { sessionNonce, mode, fontsStylesheetHref });
			// Push current unsaved draft immediately on connect.
			pushTreeUpdate(get(tree));
			const currentSelected = get(selected);
			postToFrame('bridge:block:highlight', {
				blockId: typeof currentSelected === 'string' ? currentSelected : null,
			});
			return;
		}

		if (data.sessionNonce !== sessionNonce) return;

		if (type === 'bridge:block:select') {
			const payload = data.payload as Record<string, unknown> | null;
			if (payload && typeof payload.blockId === 'string' && payload.blockId !== '') {
				select(payload.blockId);
			}
		}
	}

	// Reset bridge session whenever the target preview URL or origin changes.
	$effect(() => {
		void previewUrl;
		void allowedOrigin;
		connected = false;
		sessionNonce = '';
	});

	// Propagate lock/read-only mode changes after initial connection.
	$effect(() => {
		const nextMode = mode;
		if (connected && sessionNonce) {
			postToFrame('bridge:init', { sessionNonce, mode: nextMode });
		}
	});

	onMount(() => {
		window.addEventListener('message', onMessage);
		unsubscribeTree = tree.subscribe((nextTree) => {
			if (!connected) return;
			if (debounceTimer) clearTimeout(debounceTimer);
			debounceTimer = setTimeout(() => pushTreeUpdate(nextTree), 100);
		});
		unsubscribeSelected = selected.subscribe((blockId) => {
			if (!connected) return;
			postToFrame('bridge:block:highlight', { blockId: typeof blockId === 'string' ? blockId : null });
		});
	});

	onDestroy(() => {
		window.removeEventListener('message', onMessage);
		if (debounceTimer) clearTimeout(debounceTimer);
		unsubscribeTree?.();
		unsubscribeSelected?.();
	});
</script>

<div class="iikiti-headless-preview" data-connected={connected ? 'true' : 'false'}>
	<div class="iikiti-headless-preview__status">
		<span>{connected ? 'Live preview connected' : 'Connecting to headless preview…'}</span>
		<span class="iikiti-headless-preview__origin">{allowedOrigin}</span>
	</div>
	<iframe
		bind:this={iframeEl}
		src={previewUrl}
		title="Headless Live Preview"
		sandbox="allow-scripts allow-same-origin allow-forms allow-popups"
		referrerpolicy="no-referrer"
		class="iikiti-headless-preview__iframe"
	></iframe>
</div>

<style>
	.iikiti-headless-preview {
		display: flex;
		flex-direction: column;
		height: calc(100vh - var(--theme-bars-top, 52px));
		width: 100%;
		background: #fff;
	}
	.iikiti-headless-preview__status {
		display: flex;
		align-items: center;
		justify-content: space-between;
		padding: 6px 12px;
		font-size: 0.78rem;
		border-bottom: 1px solid var(--ik-panel-border, #ddd6cb);
		background: var(--ik-panel-bg, #f9f7f2);
		color: var(--ik-panel-text, #3a3830);
	}
	.iikiti-headless-preview__origin {
		font-family: monospace;
		opacity: 0.75;
	}
	.iikiti-headless-preview__iframe {
		flex: 1 1 auto;
		width: 100%;
		border: 0;
		background: #fff;
	}
</style>
