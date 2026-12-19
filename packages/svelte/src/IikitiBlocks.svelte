<script lang="ts">
	import type { DeliveryAsset, DeliveryBlock, DeliveryMenu } from '@iikiti/sdk';
	import type { Component } from 'svelte';
	import IikitiBlock from './IikitiBlock.svelte';

	export interface Props {
		blocks?: DeliveryBlock[];
		assets?: Record<string, DeliveryAsset>;
		menus?: Record<string, DeliveryMenu>;
		components?: Record<string, Component<any>>;
		fallback?: Component<{ block: DeliveryBlock }>;
		renderIcon?: (icon: { set?: string; name?: string }) => string | null;
		queryItem?: Record<string, unknown> | null;
		region?: string;
		preview?: boolean;
		highlightedBlockId?: string | null;
		onSelectBlock?: (blockId: string, region?: string) => void;
	}

	let {
		blocks = [],
		assets = {},
		menus = {},
		components = {},
		fallback,
		renderIcon,
		queryItem = null,
		region = 'main',
		preview = false,
		highlightedBlockId = null,
		onSelectBlock,
	}: Props = $props();
</script>

{#each blocks as block, i (block.id ?? `${block.type}-${i}`)}
	<IikitiBlock
		{block}
		{assets}
		{menus}
		{components}
		{fallback}
		{renderIcon}
		{queryItem}
		{region}
		{preview}
		{highlightedBlockId}
		{onSelectBlock}
	/>
{/each}
