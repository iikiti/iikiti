<script lang="ts">
	import { onMount } from 'svelte';
	import { selected, blockTypes, tree, updateNode, searchNode, editorSettings, updateEditorSetting, switchEditorSettingsContext, settingsDirty } from './state';
	import type { BlockNode } from './state';
	import {
		getSections,
		buildSectionNodes,
		resolveFieldControl,
		groupSectionNodes,
		resolveFieldDecorators,
		sidebarVersion,
		activeSectionId,
		setActiveSection,
		sidebarMode,
		setSidebarMode,
		getSidebarPanel,
		sidebarPanelsVersion,
		activeSettingsSectionId,
		setActiveSettingsSection,
		getSettingsSections,
		buildSettingsSectionNodes,
		settingsSectionVersion,
	} from './extensions.js';
	import FormField from '$components/FormField.svelte';
	import TextControl from './controls/TextControl.svelte';
	import RevisionsPanel from './RevisionsPanel.svelte';
	import PublishingPanel from './PublishingPanel.svelte';
	import { cleanExpiredSidebarStates, readAccordionStates, writeAccordionStates } from './sidebarPreferences.js';
	import { isEditorReadOnly } from './collab.js';

	/**
	 * Dockable settings sidebar. Docks via the viewport bars standard (default
	 * left) and renders the Content / Element / Style sections registered through
	 * the extension API — the same API plugins use. `onFlip` cycles the docked
	 * side; the active tab lives in the registry so it survives a remount.
	 */
	interface Props {
		side?: string;
		onFlip?: () => void;
		config?: Record<string, unknown>;
	}

	let { side = 'left', onFlip, config = {} }: Props = $props();
	let expandedGroups = $state<Record<string, boolean>>({});
	let activeBreakpoint = $state('base');

	onMount(() => cleanExpiredSidebarStates());

	const breakpoints = $derived.by(() => {
		const configured = config['breakpoints'] as Record<string, number> | undefined;
		return [
			{ id: 'base', label: 'Base', width: 0 },
			...Object.entries(configured ?? {})
				.filter(([id, width]) => id !== 'base' && Number.isFinite(Number(width)))
				.map(([id, width]) => ({ id, label: `${id.toUpperCase()} (${width}px+)`, width: Number(width) }))
				.sort((a, b) => a.width - b.width),
		];
	});

	function currentBreakpoint(): string {
		return tab === 'style' ? activeBreakpoint : 'base';
	}

	function legacyStyleKey(key: string): string | null {
		if (node?.type === 'container' && key === 'display') return 'layout';
		if (node?.type === 'container' && key === 'justifyContent') return 'align';
		if (node?.type !== 'container' && key === 'textAlign') return 'align';
		if (node?.type === 'icon' && key === 'fontSize') return 'size';
		return null;
	}

	function findBlockLocation(nodes: unknown, targetId: string, depth = 0, insideQuery = false): { depth: number; insideQuery: boolean } | null {
		if (!Array.isArray(nodes)) return null;
		for (const value of nodes) {
			if (!value || typeof value !== 'object') continue;
			const candidate = value as BlockNode;
			if (candidate.id === targetId) return { depth, insideQuery };
			const nested = findBlockLocation(candidate.children, targetId, depth + 1, insideQuery || candidate.type === 'query');
			if (nested) return nested;
		}
		return null;
	}

	function responsiveValue(key: string): unknown {
		const style = (node?.style ?? {}) as Record<string, Record<string, unknown>>;
		const legacyKey = legacyStyleKey(key);
		const index = breakpoints.findIndex((breakpoint) => breakpoint.id === currentBreakpoint());
		for (let current = index < 0 ? 0 : index; current >= 0; current--) {
			const layer = style[breakpoints[current].id];
			let value = layer?.[key] ?? (legacyKey ? layer?.[legacyKey] : undefined);
			if (key === 'justifyContent' && value === 'start') value = 'flex-start';
			if (key === 'justifyContent' && value === 'end') value = 'flex-end';
			if (value !== undefined && value !== null && value !== '') return value;
		}
		return undefined;
	}

	function hasBreakpointOverride(n: Record<string, unknown>): boolean {
		if (isSettingsMode || n.path !== 'style' || tab !== 'style' || activeBreakpoint === 'base') return false;
		const key = String((n.field as Record<string, unknown>).key ?? '');
		const layer = (node?.style as Record<string, Record<string, unknown>> | undefined)?.[activeBreakpoint];
		const legacyKey = legacyStyleKey(key);
		return Object.hasOwn(layer ?? {}, key) || Boolean(legacyKey && Object.hasOwn(layer ?? {}, legacyKey));
	}

	function clearBreakpointOverride(n: Record<string, unknown>) {
		if (n.path !== 'style' || !node) return;
		fieldOnChange(n, '');
	}

	const node = $derived.by(() => {
		const id = $selected;
		void $tree; // recompute when the tree mutates
		if (!id) return null;
		return searchNode(id) as BlockNode | null;
	});
	const nodeLocation = $derived.by(() => {
		if (!node) return null;
		for (const nodes of Object.values($tree)) {
			const location = findBlockLocation(nodes, node.id);
			if (location) return location;
		}
		return null;
	});
	const isAsyncFragment = $derived.by(() => {
		if (!nodeLocation || nodeLocation.insideQuery) return false;
		const mode = node?.renderMode ?? 'default';
		return mode === 'always' || (mode === 'default' && nodeLocation.depth === 0);
	});

	const ctx = $derived.by(() => {
		const n = node;
		if (!n) return null;
		return {
			node: n,
			schema: ($blockTypes[n.type] ?? {}) as Record<string, unknown>,
			blockTypes: $blockTypes,
			config,
			isAsyncFragment,
			insideQuery: nodeLocation?.insideQuery ?? false,
			update: (patch: Partial<BlockNode>) => updateNode(n.id, patch),
		};
	});
	const settingsContext = $derived($editorSettings);
	const settingsCtx = $derived({
		targetType: settingsContext.targetType,
		targetId: settingsContext.targetId,
		settings: settingsContext.values,
		values: settingsContext.values,
		update: updateEditorSetting,
	});
	const isSettingsMode = $derived($sidebarMode === 'settings');
	const isHistoryMode = $derived($sidebarMode === 'history');
	const isPublishingMode = $derived($sidebarMode === 'publishing');
	const activeCustomPanel = $derived.by(() => {
		void $sidebarPanelsVersion;
		return !isSettingsMode && !isHistoryMode && !isPublishingMode && $sidebarMode !== 'blocks'
			? getSidebarPanel($sidebarMode)
			: null;
	});
	const activeContext = $derived(isSettingsMode ? settingsCtx : ctx);

	const sections = $derived.by(() => {
		void $sidebarVersion;
		void $settingsSectionVersion;
		return isSettingsMode ? getSettingsSections(settingsContext.targetType) : getSections();
	});

	$effect(() => {
		if (!isSettingsMode || sections.length === 0 || sections.some((section) => section.id === $activeSettingsSectionId)) return;
		setActiveSettingsSection(sections[0].id);
	});

	const tab = $derived(isSettingsMode ? $activeSettingsSectionId : $activeSectionId);

	const nodes = $derived.by(() => {
		void $sidebarVersion;
		void $settingsSectionVersion;
		void $tree;
		if (isSettingsMode) return buildSettingsSectionNodes(settingsContext.targetType, tab, settingsCtx);
		if (!ctx) return [];
		return buildSectionNodes(tab, ctx);
	});

	const groups = $derived(groupSectionNodes(tab, nodes));

	$effect(() => {
		if ((!isSettingsMode && !node) || !tab) {
			expandedGroups = {};
			return;
		}
		const preferenceContext = isSettingsMode
			? { type: settingsContext.targetType, id: String(settingsContext.targetId) }
			: { type: String(config['contextType'] ?? 'unknown'), id: String(config['contextId'] ?? 'unknown') };
		expandedGroups = readAccordionStates(
			preferenceContext,
			isSettingsMode ? 'settings' : node?.id ?? '',
			tab,
		);
	});

	function persistExpandedGroups(next: Record<string, boolean>) {
		if (!isSettingsMode && !node) return;
		expandedGroups = next;
		writeAccordionStates(
			isSettingsMode
				? { type: settingsContext.targetType, id: String(settingsContext.targetId) }
				: { type: String(config['contextType'] ?? 'unknown'), id: String(config['contextId'] ?? 'unknown') },
			isSettingsMode ? 'settings' : node?.id ?? '',
			tab,
			next,
		);
	}

	function toggleGroup(groupId: string) {
		persistExpandedGroups({ ...expandedGroups, [groupId]: !expandedGroups[groupId] });
	}

	function groupIds(nodes: Record<string, unknown>[], ids: string[] = []): string[] {
		for (const item of nodes) {
			if (item.kind !== 'accordion' && item.kind !== 'group') continue;
			const id = String(item.id ?? 'general');
			if (!ids.includes(id)) ids.push(id);
			const children = item.nodes;
			if (Array.isArray(children)) groupIds(children as Record<string, unknown>[], ids);
		}
		return ids;
	}

	function setAllGroups(open: boolean) {
		persistExpandedGroups(Object.fromEntries(groupIds(groups).map((id) => [id, open])));
	}

	function groupPanelId(groupId: string) {
		return `iikiti-settings-${String(tab).replace(/[^a-zA-Z0-9_-]/g, '-')}-${groupId.replace(/[^a-zA-Z0-9_-]/g, '-')}`;
	}

	function groupIsOpen(groupId: string) {
		return expandedGroups[groupId] === true;
	}

	function fieldValue(n: Record<string, unknown>): unknown {
		if (typeof n.get === 'function') return (n.get as (c: unknown) => unknown)(isSettingsMode ? settingsCtx : ctx);
		const key = (n.field as Record<string, unknown>).key as string;
		if (isSettingsMode) return settingsContext.values[key];
		if (n.path === 'element') return node?.element?.[key];
		if (n.path === 'style') return responsiveValue(key);
		return node?.content?.[key];
	}

	function fieldOnChange(n: Record<string, unknown>, value: unknown) {
		const field = n.field as Record<string, unknown>;
		const key = field.key as string;
		const isCssField = field.type === 'css';
		const hasCompiledCss = isCssField && value !== null && typeof value === 'object' && 'source' in value;
		const fieldValue = hasCompiledCss ? (value as { source: unknown }).source : value;
		const compiledCss = hasCompiledCss ? (value as { compiled: unknown }).compiled : null;

		if (isSettingsMode) {
			if (typeof n.set === 'function') {
				(n.set as (c: unknown, v: unknown) => void)(settingsCtx, value);
				return;
			}
			updateEditorSetting(key, fieldValue);
			return;
		}
		if (!node) return;
		if (typeof n.set === 'function') {
			(n.set as (c: unknown, v: unknown) => void)(ctx, value);
			return;
		}
		if (n.path === 'element') {
			updateNode(node.id, { element: { ...(node.element ?? {}), [key]: fieldValue } });
		} else if (n.path === 'style') {
			const style = (node.style ?? {}) as Record<string, Record<string, unknown>>;
			const breakpoint = currentBreakpoint();
			const layer = { ...(style[breakpoint] ?? {}) };
			if (isCssField) {
				layer[key] = fieldValue;
				layer[`${key}Compiled`] = compiledCss;
			} else {
				const legacyKey = legacyStyleKey(key);
				if (legacyKey) delete layer[legacyKey];
				if (fieldValue === '' || fieldValue === null || fieldValue === undefined) delete layer[key];
				else layer[key] = fieldValue;
			}
			const nextStyle = { ...style };
			if (Object.keys(layer).length === 0) delete nextStyle[breakpoint];
			else nextStyle[breakpoint] = layer;
			updateNode(node.id, { style: nextStyle });
		} else {
			updateNode(node.id, { content: { ...(node.content ?? {}), [key]: fieldValue } });
		}
	}

	function addItem(n: Record<string, unknown>) {
		if ($isEditorReadOnly) return;
		const items = (n.items as unknown[]) ?? [];
		(n.onChange as (v: unknown[]) => void)([...items, {}]);
	}

	function removeItem(n: Record<string, unknown>, index: number) {
		if ($isEditorReadOnly) return;
		const items = (n.items as unknown[]) ?? [];
		(n.onChange as (v: unknown[]) => void)(items.filter((_, i) => i !== index));
	}

	function updateItem(n: Record<string, unknown>, index: number, key: string, value: unknown) {
		const items = (n.items as unknown[]) ?? [];
		(n.onChange as (v: unknown[]) => void)(
			items.map((item, i) =>
				i === index ? { ...(item as Record<string, unknown>), [key]: value } : item,
			),
		);
	}

	function changeSettingsTarget(event: Event) {
		const value = (event.currentTarget as HTMLSelectElement).value;
		const separator = value.lastIndexOf(':');
		if (separator < 0 || $settingsDirty) return;
		const targetType = value.slice(0, separator);
		const targetId = Number(value.slice(separator + 1));
		const option = settingsContext.options.find((candidate) => candidate.type === targetType && Number(candidate.id) === targetId);
		if (option) switchEditorSettingsContext(option);
	}
</script>

<div class="iikiti-settings iikiti-settings--{side}" data-tour="editor.settings">
	<div class="iikiti-settings__header">
		<h2 class="iikiti-settings__title">
			{activeCustomPanel ? activeCustomPanel.label : isPublishingMode ? 'Publishing & Workflow' : isHistoryMode ? 'Revision History' : isSettingsMode ? settingsContext.label : node ? (ctx?.schema?.label ?? node.type) : 'Settings'}
		</h2>
		<div class="iikiti-settings__header-actions">
			{#if activeCustomPanel}
				<button
					type="button"
					class="iikiti-settings__flip"
					title="Close panel"
					aria-label="Close panel"
					onclick={() => setSidebarMode('blocks')}
				>×</button>
			{/if}
			<button
				type="button"
				class="iikiti-settings__flip"
				title="Dock sidebar on another side (currently {side})"
				aria-label="Flip sidebar"
				onclick={() => onFlip?.()}
			>⇄ {side}</button>
		</div>
	</div>

	{#if activeCustomPanel}
		{@const PanelComponent = activeCustomPanel.component}
		<PanelComponent {config} onClose={() => setSidebarMode('blocks')} />
	{:else if isPublishingMode}
		<PublishingPanel />
	{:else if isHistoryMode}
		<RevisionsPanel />
	{:else if !isSettingsMode && !node}
		<p class="iikiti-settings__empty">Select a block to edit its content, element and style.</p>
	{:else}
		{#if isSettingsMode && settingsContext.options.length > 1}
			<label for="editor-settings-target" class="iikiti-settings__breakpoint">
				<span>Settings target</span>
				<select
					id="editor-settings-target"
					value={`${settingsContext.targetType}:${settingsContext.targetId}`}
					disabled={$settingsDirty}
					onchange={changeSettingsTarget}
					aria-describedby="editor-settings-target-hint"
				>
					{#each settingsContext.options as option (`${option.type}:${option.id}`)}
						<option value={`${option.type}:${option.id}`}>{option.label}</option>
					{/each}
				</select>
				<span id="editor-settings-target-hint" class="iikiti-settings__hint">
					{#if $settingsDirty}Save the current settings draft before switching targets.{:else}Homepage SEO is saved for this Site; Template settings are shared.{/if}
				</span>
			</label>
		{/if}
		<div class="iikiti-settings__tabs" role="tablist">
			{#each sections as s (s.id)}
				<button
					type="button"
					role="tab"
					aria-selected={tab === s.id}
					class:active={tab === s.id}
					data-tour="sidebar.tab.{s.id}"
					onclick={() => isSettingsMode ? setActiveSettingsSection(s.id) : setActiveSection(s.id)}
				>{s.label}</button>
			{/each}
		</div>

		<div class="iikiti-settings__body" role="tabpanel" data-tour="sidebar.section.{tab}">
			{#if !isSettingsMode && tab === 'style'}
				<label class="iikiti-settings__breakpoint">
					<span>Responsive breakpoint</span>
					<select value={activeBreakpoint} onchange={(event) => (activeBreakpoint = (event.currentTarget as HTMLSelectElement).value)}>
						{#each breakpoints as breakpoint (breakpoint.id)}
							<option value={breakpoint.id}>{breakpoint.label}</option>
						{/each}
					</select>
				</label>
			{/if}
			<div class="iikiti-settings__group-actions">
				<button type="button" onclick={() => setAllGroups(true)} disabled={groups.length === 0}>Expand all</button>
				<button type="button" onclick={() => setAllGroups(false)} disabled={groups.length === 0}>Collapse all</button>
			</div>
			{#each groups as child, i (child.id ?? i)}
				{@render renderNode(child)}
			{/each}
			{#if isSettingsMode && groups.length === 0}
				<p class="iikiti-settings__empty">No settings are available in this tab.</p>
			{/if}
		</div>
	{/if}
</div>

{#snippet renderNode(n: Record<string, unknown>)}
	{#if n.kind === 'field'}
		{@const Control = resolveFieldControl((n.field as Record<string, unknown>).type as string) ?? TextControl}
		{@const fieldKey = (n.field as Record<string, unknown>).key as string}
		{@const decorators = activeContext ? resolveFieldDecorators(n, activeContext) : []}
		<div class="iikiti-field" data-field-key={fieldKey}>
			<FormField field={n.field as { key: string; label: string; type: string }}>
				<Control
					field={n.field}
					value={fieldValue(n)}
					onChange={(v: unknown) => fieldOnChange(n, v)}
				/>
			</FormField>
			{#if hasBreakpointOverride(n)}
				<button type="button" class="iikiti-settings__reset-override" onclick={() => clearBreakpointOverride(n)}>Reset breakpoint override</button>
			{/if}
			{#each decorators as dec (dec.id)}
				{@const Decorator = dec.component}
				<span class="iikiti-field__decorator">
					<Decorator node={node} fieldNode={n} {fieldKey} ctx={activeContext} />
				</span>
			{/each}
		</div>
	{:else if n.kind === 'accordion' || n.kind === 'group'}
		{@const groupId = String(n.id ?? 'general')}
		{@const panelId = groupPanelId(groupId)}
		{@const open = groupIsOpen(groupId)}
		<section class="iikiti-settings__group" data-tour="sidebar.group.{groupId}">
			<h4 class="iikiti-settings__group-title">
				<button
					type="button"
					class="iikiti-settings__group-toggle"
					aria-expanded={open}
					aria-controls={panelId}
					onclick={() => toggleGroup(groupId)}
				>
					<span>{n.header ?? n.label}</span>
					<span class="iikiti-settings__group-chevron" aria-hidden="true">{open ? '−' : '+'}</span>
				</button>
			</h4>
			<div class="iikiti-settings__group-body" id={panelId} hidden={!open}>
				{#each (n.nodes as Record<string, unknown>[]) ?? [] as sub, i (sub.id ?? i)}
					{@render renderNode(sub)}
				{/each}
			</div>
		</section>
	{:else if n.kind === 'repeater'}
		{@const items = (n.items as unknown[]) ?? []}
		<div class="iikiti-settings__repeater" data-tour="sidebar.repeater.{n.id}">
			{#if n.showLabel}<h4 class="iikiti-settings__group-title">{n.label}</h4>{/if}
			{#if items.length === 0}
				<p class="iikiti-settings__hint">No {n.itemLabel ?? 'items'} yet.</p>
			{/if}
			{#each items as item, index (index)}
				<div class="iikiti-settings__repeater-row">
					{#each (n.fields as Record<string, unknown>[]) ?? [] as sub (sub.key)}
						{@const SubControl = resolveFieldControl(sub.type as string) ?? TextControl}
						{@const scopedId = `${String(n.id ?? 'repeater')}-${index}-${String(sub.key)}`}
						{@const scopedField = { ...sub, controlId: scopedId, labelId: `${scopedId}-label` }}
						{#if sub.type === 'toggle' || sub.type === 'media'}
							<div class="iikiti-settings__repeater-field">
								<span id={`${scopedId}-label`} class="iikiti-settings__repeater-label">{sub.label}</span>
								<SubControl
									field={scopedField}
									value={(item as Record<string, unknown>)?.[sub.key as string]}
									onChange={(v: unknown) => updateItem(n, index, sub.key as string, v)}
								/>
							</div>
						{:else}
							<label for={scopedId} class="iikiti-settings__repeater-field">
								<span class="iikiti-settings__repeater-label">{sub.label}</span>
								<SubControl
									field={scopedField}
									value={(item as Record<string, unknown>)?.[sub.key as string]}
									onChange={(v: unknown) => updateItem(n, index, sub.key as string, v)}
								/>
							</label>
						{/if}
					{/each}
					<button
						type="button"
						class="iikiti-settings__repeater-remove"
						title="Remove"
						aria-label="Remove {n.itemLabel ?? 'item'}"
						onclick={() => removeItem(n, index)}
					>×</button>
				</div>
			{/each}
			<button type="button" class="iikiti-btn iikiti-btn--sm" onclick={() => addItem(n)}>
				+ {n.addLabel ?? 'Add'}
			</button>
		</div>
	{/if}
{/snippet}

<style>
	/*
	 * The sidebar mirrors the top bar (Toolbar.svelte): same translucent
	 * panel background + blur, same `--ik-*` tokens and fallbacks, same
	 * button metrics (32px hit area, 6px radius, 10% neutral hover tint) so
	 * the two chrome pieces read as one surface. The manager pins the rail
	 * below the top stack; the border faces the canvas (dock-edge).
	 */
	.iikiti-settings {
		display: flex;
		flex-direction: column;
		gap: 8px;
		padding: 6px 8px;
		min-height: 100%;
		box-sizing: border-box;
		font-size: 1rem;
		background: color-mix(in srgb, var(--ik-panel-bg, #ffffff) 94%, transparent);
		backdrop-filter: blur(6px);
		color: var(--ik-panel-text, #111827);
	}
	.iikiti-settings--left { border-inline-end: 1px solid var(--ik-panel-border, #e5e7eb); }
	.iikiti-settings--right { border-inline-start: 1px solid var(--ik-panel-border, #e5e7eb); }
	.iikiti-settings--top { border-bottom: 1px solid var(--ik-panel-border, #e5e7eb); }
	.iikiti-settings--bottom { border-top: 1px solid var(--ik-panel-border, #e5e7eb); }
	.iikiti-settings__header {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 8px;
		height: 36px;
	}
	.iikiti-settings__title {
		font-weight: 600;
		white-space: nowrap;
		overflow: hidden;
		text-overflow: ellipsis;
	}
	.iikiti-settings__flip {
		flex-shrink: 0;
		border: none;
		border-radius: 6px;
		background: transparent;
		color: var(--ik-panel-text-muted, #6b7280);
		font-size: 1rem;
		font-weight: 500;
		height: 36px;
		padding: 0 10px;
		cursor: pointer;
		text-transform: capitalize;
		transition:
			background-color 0.12s ease,
			color 0.12s ease;
	}
	.iikiti-settings__flip:hover,
	.iikiti-settings__flip:focus-visible {
		background: color-mix(in srgb, var(--ik-panel-text, #111827) 10%, transparent);
		color: var(--ik-panel-text, #111827);
	}
	.iikiti-settings__tabs {
		display: flex;
		gap: 2px;
		flex-wrap: wrap;
		padding-bottom: 6px;
	}
	.iikiti-settings__tabs button {
		display: inline-flex;
		align-items: center;
		border: none;
		background: transparent;
		color: var(--ik-panel-text-muted, #6b7280);
		font-size: 1rem;
		font-weight: 500;
		height: 36px;
		padding: 0 10px;
		border-radius: 6px;
		cursor: pointer;
		transition:
			background-color 0.12s ease,
			color 0.12s ease;
	}
	.iikiti-settings__tabs button:hover,
	.iikiti-settings__tabs button:focus-visible {
		background: color-mix(in srgb, var(--ik-panel-text, #111827) 10%, transparent);
	}
	.iikiti-settings__tabs button.active {
		background: color-mix(in srgb, var(--ik-panel-text, #111827) 10%, transparent);
		color: var(--ik-panel-text, #111827);
		font-weight: 600;
	}
	.iikiti-settings__body {
		display: flex;
		flex-direction: column;
		gap: 10px;
	}
	.iikiti-settings__breakpoint { display: flex; flex-direction: column; gap: 4px; font-weight: 500; }
	.iikiti-settings__breakpoint select { width: 100%; min-height: 36px; border: 1px solid var(--ik-panel-border, #e5e7eb); border-radius: 6px; padding: 4px 8px; background: var(--ik-panel-bg, #fff); color: inherit; font: inherit; }
	.iikiti-settings__reset-override { margin-top: 4px; border: 0; padding: 2px 0; background: none; color: var(--ik-panel-text-muted, #6b7280); font: inherit; cursor: pointer; text-align: left; }
	.iikiti-settings__reset-override:hover { color: var(--ik-panel-text, #111827); }
	.iikiti-settings__group-actions {
		display: flex;
		justify-content: flex-end;
		gap: 8px;
	}
	.iikiti-settings__group-actions button {
		border: 0;
		background: none;
		color: var(--ik-panel-text-muted, #6b7280);
		font: inherit;
		font-size: 0.875rem;
		padding: 4px 2px;
		cursor: pointer;
	}
	.iikiti-settings__group-actions button:disabled { opacity: 0.5; cursor: default; }
	.iikiti-settings__group-actions button:not(:disabled):hover { color: var(--ik-panel-text, #111827); }
	.iikiti-settings__group-actions button:focus-visible { outline: 2px solid var(--ik-accent, #3569a8); outline-offset: 2px; }

	/* ── Field decorator affordances (e.g. query field bindings) ──
	 * Relative wrapper so decorators can sit in the input's corner. Revealed
	 * while the field is hovered/focused; always visible on touch, where a
	 * long-press opens the picker immediately. */
	.iikiti-field {
		position: relative;
	}
	.iikiti-field__decorator {
		position: absolute;
		right: 2px;
		bottom: 2px;
		z-index: var(--iikiti-z-editor-controls);
		display: inline-flex;
		opacity: 0;
		pointer-events: none;
		transition: opacity 0.12s ease;
	}
	.iikiti-field:hover .iikiti-field__decorator,
	.iikiti-field:focus-within .iikiti-field__decorator {
		opacity: 1;
		pointer-events: auto;
	}
	:global(.iikiti-touch) .iikiti-field__decorator {
		opacity: 1;
		pointer-events: auto;
	}

	.iikiti-settings__group {
		border: 1px solid var(--ik-panel-border, #e5e7eb);
		border-radius: 8px;
		padding: 8px;
	}
	.iikiti-settings__group-title { margin: 0; }
	.iikiti-settings__group-toggle {
		display: flex;
		align-items: center;
		justify-content: space-between;
		width: 100%;
		border: 0;
		padding: 2px 0 8px;
		background: none;
		color: var(--ik-panel-text-muted, #6b7280);
		font: inherit;
		font-size: 1rem;
		font-weight: 600;
		text-align: left;
		text-transform: uppercase;
		letter-spacing: 0.05em;
		cursor: pointer;
	}
	.iikiti-settings__group-toggle:focus-visible { outline: 2px solid var(--ik-accent, #3569a8); outline-offset: 2px; }
	.iikiti-settings__group-chevron { font-size: 1.25rem; line-height: 1; }
	.iikiti-settings__group-body {
		display: flex;
		flex-direction: column;
		gap: 8px;
	}
	.iikiti-settings__hint,
	.iikiti-settings__empty {
		margin: 0;
		color: var(--ik-panel-text-muted, #6b7280);
		font-size: 1rem;
	}
	.iikiti-settings__empty {
		padding: 12px 4px;
	}
	.iikiti-settings__repeater {
		display: flex;
		flex-direction: column;
		gap: 6px;
	}
	.iikiti-settings__repeater-row {
		display: grid;
		grid-template-columns: 1fr 1fr auto;
		gap: 6px;
		align-items: end;
	}
	.iikiti-settings__repeater-field {
		display: flex;
		flex-direction: column;
		gap: 2px;
	}
	.iikiti-settings__repeater-label {
		font-size: 1rem;
		text-transform: uppercase;
		letter-spacing: 0.04em;
		color: var(--ik-panel-text-muted, #6b7280);
	}
	.iikiti-settings__repeater-remove {
		border: 1px solid var(--ik-panel-border, #e5e7eb);
		border-radius: 6px;
		background: transparent;
		color: var(--ik-danger, #b91c1c);
		width: 36px;
		height: 36px;
		cursor: pointer;
		line-height: 1;
	}
	.iikiti-settings__repeater-remove:hover {
		background: color-mix(in srgb, var(--ik-danger, #b91c1c) 12%, transparent);
	}
</style>
