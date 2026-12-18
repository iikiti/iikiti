<script lang="ts">
	import { onDestroy } from 'svelte';
	import { get } from 'svelte/store';
	import {
		registerBlock,
		select,
		selected,
		openAddBlockDialog,
		allowedChildTypes,
		blockTypes,
		editorConfig,
		searchNode,
	} from './state';
	import type { BlockNode } from './state';
	import BlockContent from './BlockContent.svelte';
	import { collabPeers } from './collab.js';
	import { blockBadgesVersion, resolveBlockBadges } from './extensions.js';
	import { blockRootClass, customCssStyleText, hasResponsiveOverrides, responsiveStyleText, styleTargetSelector, styleText } from './styleValues.js';

	let {
		node,
		regionId,
		readonly = false,
		parentId = null,
		index = 0,
		isFirst = false,
		isLast = false,
		compact = false,
	}: {
		node: BlockNode;
		regionId: string;
		readonly?: boolean;
		parentId?: string | null;
		index?: number;
		isFirst?: boolean;
		isLast?: boolean;
		compact?: boolean;
	} = $props();

	let blockElement = $state<HTMLDivElement | null>(null);
	let hoverActive = $state(false);
	let hoveredDescendant = $state(false);
	let hoverTimer: ReturnType<typeof setTimeout> | null = null;
	let lastPointerX = 0;
	let lastPointerY = 0;
	const isSelected = $derived(!readonly && $selected === node.id);
	const peersOnBlock = $derived($collabPeers.filter((p) => p.blockId === node.id));
	const customBadges = $derived.by(() => {
		void $blockBadgesVersion;
		return resolveBlockBadges(node);
	});
	const primaryPeerColor = $derived(
		peersOnBlock.length > 0 && /^#[0-9a-f]{6}$/i.test(peersOnBlock[0].color || '')
			? peersOnBlock[0].color
			: null,
	);
	const schema = $derived(($blockTypes[node.type] ?? {}) as Record<string, unknown>);
	const styleFields = $derived((schema['styleFields'] as Array<Record<string, unknown>> | undefined) ?? []);
	const targetStyle = $derived(styleText(node.style ?? {}, node.type, styleFields));
	const widgetClass = $derived(blockRootClass(node));
	const elementId = $derived(typeof node.element?.id === 'string' ? node.element.id.trim() : '');
	const hasResponsiveStyle = $derived(
		hasResponsiveOverrides(node, styleFields, ($editorConfig['breakpoints'] as Record<string, number> | undefined) ?? {}),
	);
	const inlineStyle = $derived(hasResponsiveStyle ? '' : targetStyle);
	const baseStyle = $derived(['container', 'query', 'image', 'icon'].includes(node.type) ? '' : inlineStyle);

	function clearHoverTimer() {
		if (hoverTimer === null) return;
		clearTimeout(hoverTimer);
		hoverTimer = null;
	}

	function scheduleHoverActivation() {
		if (hoverActive || hoverTimer !== null) return;
		hoverTimer = setTimeout(() => {
			hoverTimer = null;
			const deepestBlock = blockElement?.ownerDocument.elementFromPoint(lastPointerX, lastPointerY)?.closest('[data-block-node]');
			if (blockElement?.matches(':hover') && deepestBlock === blockElement) hoverActive = true;
		}, 140);
	}

	function updatePointerTarget(event: PointerEvent) {
		lastPointerX = event.clientX;
		lastPointerY = event.clientY;
		const target = event.target;
		if (!(target instanceof Element)) return;

		const activeBlock = target.closest<HTMLElement>('[data-block-node]');
		if (!activeBlock) return;

		let ancestor: HTMLElement | null = activeBlock;
		while (ancestor) {
			ancestor.dispatchEvent(new CustomEvent('iikiti-pointer-target', {
				bubbles: false,
				detail: { activeBlock },
			}));
			ancestor = ancestor.parentElement?.closest<HTMLElement>('[data-block-node]') ?? null;
		}
	}


	function handlePointerTarget(event: Event) {
		const activeBlock = (event as CustomEvent<{ activeBlock: Element }>).detail.activeBlock;
		const isActiveBlock = activeBlock === blockElement;
		hoveredDescendant = !isActiveBlock;
		if (!isActiveBlock) {
			hoverActive = false;
			clearHoverTimer();
			return;
		}
		scheduleHoverActivation();
	}

	function handlePointerMove(event: PointerEvent) {
		updatePointerTarget(event);
	}

	function selectBlock(event: MouseEvent) {
		event.stopPropagation();
		select(node.id);
	}

	function allowedTypesAtParent(): string[] {
		if (!parentId) return ['container'];
		const parent = searchNode(parentId);
		return parent ? allowedChildTypes(parent.type, get(blockTypes)) : [];
	}

	function insertAt(position: number, event: MouseEvent) {
		event.stopPropagation();
		event.preventDefault();
		openAddBlockDialog({ regionId, parentId, position, allowedTypes: allowedTypesAtParent() });
	}

	$effect(() => {
		if (!blockElement || readonly) return;
		blockElement.dataset.blockId = node.id;
		blockElement.dataset.blockType = node.type;
		registerBlock(node.id, blockElement);
	});

	$effect(() => {
		if (typeof document === 'undefined') return;
		const hasCompiledCustomCss = Object.values(node.style ?? {}).some((layer) =>
			Boolean(layer) && typeof layer === 'object' && Object.prototype.hasOwnProperty.call(layer, 'customCssCompiled'),
		);
		if (!hasCompiledCustomCss) return;

		const breakpoints = ($editorConfig['breakpoints'] as Record<string, number> | undefined) ?? {};
		const selector = styleTargetSelector(node);
		const css = [
			responsiveStyleText(node, breakpoints, styleFields, selector),
			customCssStyleText(node, breakpoints, selector),
		].filter(Boolean).join('\n');
		const styleId = `iikiti-custom-css-block-${node.id}`;
		let styleElement = document.getElementById(styleId) as HTMLStyleElement | null;
		if (!css) {
			styleElement?.remove();
			return;
		}
		if (!styleElement) {
			styleElement = document.createElement('style');
			styleElement.id = styleId;
			styleElement.dataset.iikitiBlockStyle = node.id;
			document.head.append(styleElement);
		}
		styleElement.textContent = css;
	});

	$effect(() => {
		if (!blockElement || readonly) return;
		blockElement.addEventListener('iikiti-pointer-target', handlePointerTarget);
		return () => blockElement?.removeEventListener('iikiti-pointer-target', handlePointerTarget);
	});

	onDestroy(() => {
		clearHoverTimer();
		if (!readonly) registerBlock(node.id, null);
		if (typeof document !== 'undefined') {
			document.getElementById(`iikiti-custom-css-block-${node.id}`)?.remove();
		}
	});
</script>

{#if readonly}
	<div bind:this={blockElement} class="iikiti-block-preview iikiti-block-preview--readonly" data-block-node data-block-readonly data-block-id={node.id} data-block-type={node.type}>
		{#if customBadges.length > 0}
			<div class="iikiti-block-custom-badges">
				{#each customBadges as badge (badge.id)}
					<button
						type="button"
						class="iikiti-block-custom-badge"
						class:iikiti-block-custom-badge--warning={badge.tone === 'warning'}
						title={badge.title ?? badge.label}
						aria-label={badge.title ?? badge.label}
						onclick={(event) => {
							event.stopPropagation();
							event.preventDefault();
							badge.onClick?.(node);
						}}
					>{badge.label}</button>
				{/each}
			</div>
		{/if}
		<div class="iikiti-block-preview__content" data-style-target={node.id} style={baseStyle || undefined}>
			<BlockContent {node} {regionId} {readonly} parentId={node.id} {widgetClass} {elementId} targetStyle={inlineStyle} />
		</div>
	</div>
{:else}
	<div
		bind:this={blockElement}
		class="iikiti-block-preview"
		class:selected={isSelected}
		class:compact
		class:iikiti-block-preview--first={isFirst}
		class:iikiti-block-preview--last={isLast}
		class:iikiti-block-preview--hover-active={hoverActive}
		class:iikiti-block-preview--hover-ancestor={hoveredDescendant}
		data-block-node
		data-block-id={node.id}
		data-block-type={node.type}
		style={primaryPeerColor && !isSelected ? `outline: 2px solid ${primaryPeerColor}; outline-offset: 2px;` : undefined}
		tabindex="0"
		role="button"
		aria-label="Select block"
		onpointermove={handlePointerMove}
		onclick={selectBlock}
		onkeydown={(event) => {
			if (event.key === 'Enter' || event.key === ' ') {
				event.preventDefault();
				selectBlock(event);
			}
		}}
	>
		{#if customBadges.length > 0}
			<div class="iikiti-block-custom-badges">
				{#each customBadges as badge (badge.id)}
					<button
						type="button"
						class="iikiti-block-custom-badge"
						class:iikiti-block-custom-badge--warning={badge.tone === 'warning'}
						title={badge.title ?? badge.label}
						aria-label={badge.title ?? badge.label}
						onclick={(event) => {
							event.stopPropagation();
							event.preventDefault();
							badge.onClick?.(node);
						}}
					>{badge.label}</button>
				{/each}
			</div>
		{/if}
		{#if peersOnBlock.length > 0}
			<div class="iikiti-block-peer-badges" aria-hidden="true">
				{#each peersOnBlock.slice(0, 3) as peer (`${peer.userId}`)}
					{@const badgeColor = /^#[0-9a-f]{6}$/i.test(peer.color || '') ? peer.color : '#2563eb'}
					<span class="iikiti-block-peer-badge" style="background:{badgeColor};">{peer.displayName || 'Collaborator'}</span>
				{/each}
			</div>
		{/if}
		<div class="iikiti-block-preview__content" data-style-target={node.id} style={baseStyle || undefined}>
			<BlockContent {node} {regionId} {parentId} {readonly} {widgetClass} {elementId} targetStyle={inlineStyle} />
		</div>
		<button type="button" class="iikiti-insert-btn iikiti-insert-btn--before" title="Insert block before" aria-label="Insert block before" onclick={(event) => insertAt(index, event)}>
			<span aria-hidden="true">+</span>
		</button>
		<button type="button" class="iikiti-insert-btn iikiti-insert-btn--after" title="Insert block after" aria-label="Insert block after" onclick={(event) => insertAt(index + 1, event)}>
			<span aria-hidden="true">+</span>
		</button>
	</div>
{/if}

<style>
	.iikiti-block-preview[data-block-node] { position: relative; }
	.iikiti-block-custom-badges {
		position: absolute;
		top: 4px;
		left: 6px;
		z-index: var(--iikiti-z-editor-controls);
		display: inline-flex;
		gap: 4px;
		pointer-events: auto;
	}
	.iikiti-block-custom-badge {
		min-height: 24px;
		padding: 2px 8px;
		border: 1px solid color-mix(in srgb, #1d4ed8 35%, transparent);
		border-radius: 999px;
		background: #1d4ed8;
		color: #fff;
		font-size: 0.72rem;
		font-weight: 600;
		line-height: 1.3;
		white-space: nowrap;
		cursor: pointer;
		box-shadow: 0 1px 3px rgba(0, 0, 0, 0.2);
	}
	.iikiti-block-custom-badge--warning {
		background: #b45309;
		border-color: color-mix(in srgb, #b45309 45%, transparent);
	}
	.iikiti-block-custom-badge:focus-visible {
		outline: 2px solid var(--ik-accent, #2563eb);
		outline-offset: 2px;
	}
	.iikiti-block-peer-badges {
		position: absolute;
		top: -10px;
		right: 6px;
		z-index: 20;
		display: inline-flex;
		gap: 4px;
		pointer-events: none;
	}
	.iikiti-block-peer-badge {
		padding: 1px 6px;
		border-radius: 999px;
		color: #fff;
		font-size: 0.7rem;
		font-weight: 600;
		line-height: 1.3;
		white-space: nowrap;
		box-shadow: 0 1px 3px rgba(0, 0, 0, 0.2);
	}
	.iikiti-block-preview--readonly { pointer-events: none; }
	.iikiti-block-preview:not(.iikiti-block-preview--readonly) {
		margin-block: 0;
		padding-block: 0;
		transition: outline-color 0.15s ease;
	}
	.iikiti-block-preview--hover-ancestor {
		position: relative;
		z-index: 1;
		padding-block: 12px;
		outline: 1px dashed #9ca3af;
		outline-offset: 4px;
	}
	.iikiti-block-preview--hover-active {
		margin-block: 12px;
		padding-block: 24px;
		outline: 1px dashed #93c5fd;
		outline-offset: 1px;
	}
	.iikiti-block-preview--first.iikiti-block-preview--hover-active,
	.iikiti-block-preview--first.iikiti-block-preview--hover-ancestor { padding-top: 48px; }
	.iikiti-block-preview--last.iikiti-block-preview--hover-active,
	.iikiti-block-preview--last.iikiti-block-preview--hover-ancestor { padding-bottom: 48px; }
	.iikiti-block-preview--hover-active { outline: 1px dashed #93c5fd; outline-offset: 1px; }
	@media (pointer: coarse), (hover: none) {
		.iikiti-block-preview.selected {
			margin-block: 12px;
			padding-block: 24px;
		}
		.iikiti-block-preview--first.selected { padding-top: 48px; }
		.iikiti-block-preview--last.selected { padding-bottom: 48px; }
	}
	@media (prefers-reduced-motion: reduce) {
		.iikiti-block-preview:not(.iikiti-block-preview--readonly) { transition: none; }
	}
	.iikiti-block-preview::before,
	.iikiti-block-preview::after {
		position: absolute;
		left: 0;
		z-index: var(--iikiti-z-editor-controls);
		width: 100%;
		height: 56px;
		content: '';
		pointer-events: none;
	}
	.iikiti-block-preview::before { bottom: 100%; }
	.iikiti-block-preview::after { top: 100%; }
	.iikiti-block-preview--first::before,
	.iikiti-block-preview--last::after { height: 80px; }
	.iikiti-block-preview--hover-active::before,
	.iikiti-block-preview--hover-active::after { pointer-events: auto; }
	.iikiti-insert-btn {
		position: absolute;
		top: 0;
		left: 50%;
		z-index: var(--iikiti-z-editor-controls);
		display: flex;
		align-items: center;
		justify-content: center;
		width: 32px;
		height: 32px;
		padding: 0;
		border: 0;
		border-radius: 50%;
		background: var(--ik-panel-bg, #ffffff);
		color: var(--ik-accent, #a6613c);
		font-size: 1rem;
		line-height: 1;
		cursor: pointer;
		visibility: hidden;
		opacity: 0;
		pointer-events: none;
		transition: transform 0.18s ease, opacity 0.12s ease, visibility 0s linear 0.12s;
		transform: translate(-50%, -100%);
	}
	.iikiti-insert-btn::before {
		position: absolute;
		inset: 0;
		border: 1px solid var(--ik-panel-border, #d1d5db);
		border-radius: 50%;
		background: var(--ik-panel-bg, #ffffff);
		box-shadow: 0 1px 4px rgba(0, 0, 0, 0.18);
		content: '';
	}
	.iikiti-insert-btn > span { position: relative; z-index: 1; font-size: 20px; line-height: 1; }
	.iikiti-insert-btn--before { transform: translate(-50%, -100%); }
	.iikiti-insert-btn--after { top: auto; bottom: 0; transform: translate(-50%, 100%); }
	.iikiti-block-preview--first > .iikiti-insert-btn--before { top: 32px; }
	.iikiti-block-preview--last > .iikiti-insert-btn--after { bottom: 32px; }
	.iikiti-block-preview--hover-active > .iikiti-insert-btn,
	.iikiti-insert-btn:focus-visible { visibility: visible; opacity: 1; pointer-events: auto; transition-delay: 0s; }
	.iikiti-insert-btn:hover::before,
	.iikiti-insert-btn:focus-visible::before { border-color: color-mix(in srgb, var(--ik-accent, #a6613c) 70%, var(--ik-panel-border, #d1d5db)); }
</style>
