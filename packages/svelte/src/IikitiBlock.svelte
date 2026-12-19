<script lang="ts">
	import type { DeliveryAsset, DeliveryBlock, DeliveryMenu, DeliveryMenuItem } from '@iikiti/sdk';
	import { getEditAttributes } from '@iikiti/sdk/bridge';
	import { blockElementAttrs, blockStyleToCss, sanitizeHexColor, sanitizeMediaUrl, sanitizeUrl } from '@iikiti/sdk/styles';
	import type { Component } from 'svelte';
	import Self from './IikitiBlock.svelte';

	export interface Props {
		block: DeliveryBlock;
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
		block,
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

	const CustomComponent = $derived(components[block.type]);
	const styleStr = $derived(blockStyleToCss(block.style));
	const elemAttrs = $derived(blockElementAttrs(block.element));
	const editAttrs = $derived(getEditAttributes(block, { region, enabled: preview }));
	const isHighlighted = $derived(preview && !!block.id && highlightedBlockId === block.id);
	const mergedAttrs = $derived({
		...elemAttrs,
		...editAttrs,
		...(styleStr ? { style: styleStr } : {}),
		...(isHighlighted ? { 'data-iikiti-highlighted': 'true' } : {}),
	});

	function resolveProps(raw: Record<string, unknown>): Record<string, unknown> {
		if (!queryItem || !block.bindings) return raw;
		const resolved: Record<string, unknown> = { ...raw };
		for (const [propKey, fieldKey] of Object.entries(block.bindings)) {
			if (fieldKey in queryItem && queryItem[fieldKey] !== undefined) {
				resolved[propKey] = queryItem[fieldKey];
			}
		}
		return resolved;
	}

	const props = $derived(resolveProps((block.props ?? {}) as Record<string, unknown>));

	function handleClick(event: MouseEvent): void {
		if (!preview || !block.id || !onSelectBlock) return;
		event.stopPropagation();
		onSelectBlock(block.id, region);
	}

	function resolveImageAsset(p: Record<string, unknown>): DeliveryAsset | null {
		const source = p.source as { source?: string; assetId?: number | null; url?: string } | undefined;
		if (source?.source === 'asset' && source.assetId != null) {
			return assets[String(source.assetId)] ?? null;
		}
		return null;
	}

	function resolveMenuItems(p: Record<string, unknown>): DeliveryMenuItem[] {
		const slug = typeof p.menuSlug === 'string' ? p.menuSlug : '';
		const location = typeof p.location === 'string' ? p.location : '';
		const menu = (slug && menus[slug]) || (location && menus[location]) || null;
		return menu?.items ?? [];
	}

	function safeFocal(val: unknown): number {
		const num = typeof val === 'number' ? val : Number(val);
		return Number.isFinite(num) ? Math.max(0, Math.min(100, num)) : 50;
	}

	const ALLOWED_INLINE_TAGS = new Set(['span', 'em', 'strong', 'b', 'u', 'i', 'small', 'code', 'mark']);
	const ALLOWED_HEADING_TAGS = new Set(['h2', 'h3', 'h4', 'h5', 'h6']);
</script>

{#if CustomComponent}
	<CustomComponent {block} {assets} {menus} {queryItem} {region} {preview} {...mergedAttrs} />
{:else if block.type === 'container'}
	<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_static_element_interactions -->
	<div {...mergedAttrs} onclick={preview ? handleClick : undefined}>
		{#each block.children ?? [] as child, i (child.id ?? `${child.type}-${i}`)}
			<Self block={child} {assets} {menus} {components} {fallback} {renderIcon} {queryItem} {region} {preview} {highlightedBlockId} {onSelectBlock} />
		{/each}
	</div>
{:else if block.type === 'dynamic'}
	<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_static_element_interactions -->
	<div {...mergedAttrs} onclick={preview ? handleClick : undefined}></div>
{:else if block.type === 'heading'}
	{@const level = String(props.level ?? '2')}
	{@const tag = ALLOWED_HEADING_TAGS.has(`h${level}`) ? `h${level}` : 'h2'}
	<svelte:element this={tag} {...mergedAttrs} onclick={preview ? handleClick : undefined}>
		{#if block.children?.length}
			{#each block.children as child, i (child.id ?? `${child.type}-${i}`)}
				<Self block={child} {assets} {menus} {components} {fallback} {renderIcon} {queryItem} {region} {preview} {highlightedBlockId} {onSelectBlock} />
			{/each}
		{:else}
			{String(props.text ?? '')}
		{/if}
	</svelte:element>
{:else if block.type === 'inline_text'}
	{@const rawTag = String(props.tag ?? 'plain')}
	{@const text = String(props.text ?? '')}
	{#if ALLOWED_INLINE_TAGS.has(rawTag)}
		<svelte:element this={rawTag} {...mergedAttrs}>{text}</svelte:element>
	{:else}
		{text}
	{/if}
{:else if block.type === 'text'}
	<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_static_element_interactions -->
	<div {...mergedAttrs} onclick={preview ? handleClick : undefined}>
		{@html String(props.content ?? '')}
	</div>
{:else if block.type === 'image'}
	{@const asset = resolveImageAsset(props)}
	{@const source = props.source as { url?: string } | undefined}
	{@const src = asset?.url ? sanitizeMediaUrl(asset.url) : sanitizeMediaUrl(source?.url)}
	{@const link = sanitizeUrl(props.link as string | undefined)}
	{@const alt = props.decorative ? '' : String(props.alt || asset?.alt || '')}
	{@const caption = String(props.caption ?? '')}
	{@const focalX = safeFocal(asset?.focalPoint?.x)}
	{@const focalY = safeFocal(asset?.focalPoint?.y)}
	{@const bg = sanitizeHexColor(asset?.dominantColor)}
	{@const sizes = String(props.sizes || asset?.sizes || '100vw')}
	{@const imgStyle = `object-position: ${focalX}% ${focalY}%${bg ? `; background-color: ${bg}` : ''}`}
	{#if src}
		<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
		<figure {...mergedAttrs} onclick={preview ? handleClick : undefined}>
			{#if link}
				<a href={link}>
					<img
						{src}
						srcset={asset?.srcset || undefined}
						{sizes}
						width={asset?.width ?? undefined}
						height={asset?.height ?? undefined}
						{alt}
						loading={props.loading === 'eager' ? 'eager' : 'lazy'}
						fetchpriority={props.fetchpriority === 'high' || props.fetchpriority === 'low' ? props.fetchpriority : 'auto'}
						style={imgStyle}
					/>
				</a>
			{:else}
				<img
					{src}
					srcset={asset?.srcset || undefined}
					{sizes}
					width={asset?.width ?? undefined}
					height={asset?.height ?? undefined}
					{alt}
					loading={props.loading === 'eager' ? 'eager' : 'lazy'}
					fetchpriority={props.fetchpriority === 'high' || props.fetchpriority === 'low' ? props.fetchpriority : 'auto'}
					style={imgStyle}
				/>
			{/if}
			{#if caption}
				<figcaption>{caption}</figcaption>
			{/if}
		</figure>
	{/if}
{:else if block.type === 'icon'}
	{@const iconMeta = props.icon as { set?: string; name?: string; class?: string | null } | undefined}
	{@const resolvedLabel = renderIcon ? renderIcon({ set: iconMeta?.set, name: iconMeta?.name ?? String(props.name ?? '') }) : null}
	<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_static_element_interactions -->
	<span {...mergedAttrs} aria-hidden="true" onclick={preview ? handleClick : undefined}>
		{#if resolvedLabel}
			{resolvedLabel}
		{:else if iconMeta?.class}
			<i class={iconMeta.class}></i>
		{:else}
			{String(props.name ?? '')}
		{/if}
	</span>
{:else if block.type === 'query'}
	{@const items = (block as { items?: Array<Record<string, unknown>> }).items ?? []}
	<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_static_element_interactions -->
	<div {...mergedAttrs} onclick={preview ? handleClick : undefined}>
		{#each items as item, idx (idx)}
			{#each block.children ?? [] as child, i (child.id ?? `${child.type}-${idx}-${i}`)}
				<Self block={child} {assets} {menus} {components} {fallback} {renderIcon} queryItem={item} {region} {preview} {highlightedBlockId} {onSelectBlock} />
			{/each}
		{/each}
	</div>
{:else if block.type === 'synced_component'}
	<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_static_element_interactions -->
	<div {...mergedAttrs} onclick={preview ? handleClick : undefined}>
		{#each block.children ?? [] as child, i (child.id ?? `${child.type}-${i}`)}
			<Self block={child} {assets} {menus} {components} {fallback} {renderIcon} {queryItem} {region} {preview} {highlightedBlockId} {onSelectBlock} />
		{/each}
	</div>
{:else if block.type === 'navigation'}
	{@const navItems = resolveMenuItems(props)}
	<nav {...mergedAttrs} aria-label={String(props.ariaLabel || 'Navigation')} data-orientation={String(props.orientation ?? 'horizontal')}>
		{#if navItems.length > 0}
			<ul>
				{#each navItems as item, i (item.id ?? `${item.label}-${i}`)}
					{@const href = sanitizeUrl(item.url)}
					<li>
						{#if href}
							<a {href} target={item.target === '_blank' ? '_blank' : undefined} rel={item.target === '_blank' ? 'noopener noreferrer' : undefined}>{item.label}</a>
						{:else}
							<span>{item.label}</span>
						{/if}
					</li>
				{/each}
			</ul>
		{/if}
	</nav>
{:else if fallback}
	{@const Fallback = fallback}
	<Fallback {block} />
{/if}
