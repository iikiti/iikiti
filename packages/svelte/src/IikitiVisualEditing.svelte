<script lang="ts">
	import { onDestroy, onMount } from 'svelte';
	import type { DeliveryAsset, DeliveryContent } from '@iikiti/sdk';
	import { createVisualEditingBridge, mountStandaloneOverlay } from '@iikiti/sdk/bridge';
	import type { VisualEditingBridge } from '@iikiti/sdk/bridge';

	export interface Props {
		allowedOrigin: string;
		cmsOrigin?: string;
		path?: string;
		locale?: string | null;
		onContentUpdate?: (content: DeliveryContent, assets?: Record<string, DeliveryAsset>) => void;
		onHighlightChange?: (blockId: string | null) => void;
		bridgeRef?: (bridge: VisualEditingBridge) => void;
	}

	let {
		allowedOrigin,
		cmsOrigin = allowedOrigin,
		path,
		locale = null,
		onContentUpdate,
		onHighlightChange,
		bridgeRef,
	}: Props = $props();

	let bridge: VisualEditingBridge | null = null;
	let cleanupOverlay: (() => void) | null = null;

	onMount(() => {
		bridge = createVisualEditingBridge({
			allowedOrigin,
			path,
			locale,
			onContentUpdate: (payload) => onContentUpdate?.(payload.content, payload.assets),
			onBlockHighlight: (blockId) => onHighlightChange?.(blockId),
		});
		bridgeRef?.(bridge);

		if (typeof window !== 'undefined' && window.self === window.top) {
			cleanupOverlay = mountStandaloneOverlay({ cmsOrigin, path });
		}
	});

	onDestroy(() => {
		bridge?.destroy();
		cleanupOverlay?.();
	});
</script>
