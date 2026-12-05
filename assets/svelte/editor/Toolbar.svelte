<script lang="ts">
	import { onMount } from 'svelte';
	import {
		undo,
		redo,
		saveDraft,
		publish,
		canPublish,
		canUndo,
		canRedo,
		dirty,
		layersOpen,
		activeRegion,
		regions,
		tree,
		openAddBlockDialog,
		openLayoutDialog,
		regionAllowedTypes,
		selected,
		blockTypes,
		allowedChildTypes,
		searchNode,
		editorConfig,
		publishingStatus,
		previewLinksModalOpen,
		autosaveStatus,
	} from './state';
	import { setSidebarMode, sidebarMode } from './extensions.js';
	import { toolbarActionsVersion, getToolbarActions, runToolbarAction } from './toolbarActions.js';
	import { collabPeers, collabStatus, editingMode, lockState, isEditorReadOnly } from './collab.js';
	import { addBlockTarget } from './blockClipboard';
	import Icon from '$components/Icon.svelte';
	import Tooltip from '$components/Tooltip.svelte';

	/**
	 * Editor top bar. Mounted by Editor.svelte into a bars-standard top slot
	 * (`iikiti.bars.register(null, { side: 'top', order: -100, sticky: true })`)
	 * so it is sticky — always pinned at the viewport edge — while pushing the
	 * page content down via document flow instead of covering it.
	 *
	 * All chrome colours flow from the shared `--ik-*` theme tokens, which
	 * flip with the `.dark` class applied by the layout's theme bootstrap —
	 * the sun/moon toggle below exposes the front-end theme API
	 * (`iikiti.theme.toggle()`, localStorage-persisted) directly on the bar.
	 */
	let dark = $state(false);
	const settingsLabel = $derived(String($editorConfig['settingsLabel'] ?? 'Template Settings'));
	const supportedLocales = $derived(Array.isArray($editorConfig['supportedLocales']) ? ($editorConfig['supportedLocales'] as string[]) : []);
	const activeContentLocale = $derived(typeof $editorConfig['contentLocale'] === 'string' ? $editorConfig['contentLocale'] : '');
	const pluginToolbarActions = $derived.by(() => {
		void $toolbarActionsVersion;
		return getToolbarActions({
			activeRegion: $activeRegion,
			selected: $selected,
			readOnly: $isEditorReadOnly,
			config: $editorConfig,
		});
	});

	function switchContentLocale(nextLocale: string, selectEl?: HTMLSelectElement) {
		if (nextLocale === activeContentLocale) return;
		if ($dirty && !window.confirm('You have unsaved changes. Switch content locale and discard them?')) {
			if (selectEl) selectEl.value = activeContentLocale;
			return;
		}
		const url = new URL(window.location.href);
		if (nextLocale) url.searchParams.set('contentLocale', nextLocale);
		else url.searchParams.delete('contentLocale');
		window.location.href = url.toString();
	}

	onMount(() => {
		dark = document.documentElement.classList.contains('dark');
	});

	function toggleTheme() {
		const api = (window as unknown as { iikiti?: { theme?: { toggle?: () => void } } });
		if (api.iikiti?.theme?.toggle) {
			api.iikiti.theme.toggle();
		} else {
			// Fallback if the front-end theme helper is unavailable.
			document.documentElement.classList.toggle('dark');
			try {
				localStorage.setItem('theme', document.documentElement.classList.contains('dark') ? 'dark' : 'light');
			} catch {
				/* storage unavailable */
			}
		}
		dark = document.documentElement.classList.contains('dark');
	}

	function onSave() {
		void saveDraft();
	}

	function toggleLayers() {
		layersOpen.update((v) => !v);
	}

	function toggleSettings() {
		setSidebarMode($sidebarMode === 'settings' ? 'blocks' : 'settings');
	}

	function toggleHistory() {
		setSidebarMode($sidebarMode === 'history' ? 'blocks' : 'history');
	}

	function togglePublishing() {
		setSidebarMode($sidebarMode === 'publishing' ? 'blocks' : 'publishing');
	}

	/**
	 * Open the shared Add block dialog. With a block selected it targets that block
	 * (its children, or the next sibling for a non-container) so the palette lists
	 * what that block allows; with nothing selected it appends to the region root.
	 */
	function openAddBlock() {
		const rid = $activeRegion;
		if (!rid) return;
		const target = addBlockTarget({
			selectedId: $selected,
			tree: $tree,
			regionId: rid,
			blockTypes: $blockTypes,
		});
		if (!target) return;
		const allowedTypes = target.parentId
			? allowedChildTypes(searchNode(target.parentId)?.type ?? '', $blockTypes)
			: regionAllowedTypes(rid, $regions);
		openAddBlockDialog({
			regionId: target.regionId,
			parentId: target.parentId,
			position: target.position,
			allowedTypes,
		});
	}
</script>

<div class="iikiti-editor-toolbar" role="toolbar" aria-label="Block editor actions">
	<Tooltip content="Add block">
		<button
			type="button"
			class="iikiti-editor-btn"
			disabled={$isEditorReadOnly}
			onclick={openAddBlock}
			data-tour="toolbar.add"
			aria-label="Add block"
		>
			<Icon name="plus" size={18} />
		</button>
	</Tooltip>

	<Tooltip content="Layout">
		<button
			type="button"
			class="iikiti-editor-btn"
			disabled={$isEditorReadOnly}
			onclick={() => openLayoutDialog()}
			data-tour="toolbar.layout"
			aria-label="Layout"
		>
			<Icon name="panel-top" size={18} />
		</button>
	</Tooltip>

	<Tooltip content={$sidebarMode === 'settings' ? `Close ${settingsLabel}` : settingsLabel}>
		<button
			type="button"
			class="iikiti-editor-btn"
			class:active={$sidebarMode === 'settings'}
			aria-pressed={$sidebarMode === 'settings'}
			onclick={toggleSettings}
			data-tour="toolbar.settings"
			aria-label={settingsLabel}
		>
			<Icon name="settings" size={18} />
		</button>
	</Tooltip>

	<Tooltip content={$sidebarMode === 'history' ? 'Close history' : 'Revision history'}>
		<button
			type="button"
			class="iikiti-editor-btn"
			class:active={$sidebarMode === 'history'}
			aria-pressed={$sidebarMode === 'history'}
			onclick={toggleHistory}
			data-tour="toolbar.history"
			aria-label="Revision history"
		>
			<Icon name="history" size={18} />
		</button>
	</Tooltip>

	<Tooltip content="Undo">
		<button
			type="button"
			class="iikiti-editor-btn"
			disabled={$isEditorReadOnly || !$canUndo}
			onclick={undo}
			data-tour="toolbar.undo"
			aria-label="Undo"
		>
			<Icon name="undo-2" size={18} />
		</button>
	</Tooltip>

	<Tooltip content="Redo">
		<button
			type="button"
			class="iikiti-editor-btn"
			disabled={$isEditorReadOnly || !$canRedo}
			onclick={redo}
			data-tour="toolbar.redo"
			aria-label="Redo"
		>
			<Icon name="redo-2" size={18} />
		</button>
	</Tooltip>

	<span class="iikiti-editor-toolbar__divider" aria-hidden="true"></span>

	<Tooltip content={$dirty ? 'Save draft (unsaved changes)' : 'Save draft'}>
		<button
			type="button"
			class="iikiti-editor-btn"
			disabled={$isEditorReadOnly}
			data-dirty={$dirty ? 'true' : undefined}
			onclick={onSave}
			data-tour="toolbar.save"
			aria-label="Save draft"
		>
			<Icon name="save" size={18} />
		</button>
	</Tooltip>

	{#if $canPublish}
		<Tooltip content="Publish">
			<button
				type="button"
				class="iikiti-editor-btn iikiti-editor-btn--primary"
				disabled={$isEditorReadOnly}
				onclick={() => publish()}
				data-tour="toolbar.publish"
				aria-label="Publish"
			>
				<Icon name="rocket" size={18} />
			</button>
		</Tooltip>
	{/if}

	{#if $publishingStatus}
		<Tooltip content={$sidebarMode === 'publishing' ? 'Close workflow panel' : 'Editorial workflow & scheduling'}>
			<button
				type="button"
				class="iikiti-editor-btn iikiti-editor-btn--status"
				class:active={$sidebarMode === 'publishing'}
				aria-pressed={$sidebarMode === 'publishing'}
				onclick={togglePublishing}
				data-tour="toolbar.publishing"
				aria-label="Editorial workflow"
			>
				<span class="iikiti-editor-status-pill" data-live={$publishingStatus.isLive ? 'true' : 'false'}>
					{$publishingStatus.lifecycleState}
				</span>
			</button>
		</Tooltip>

		<Tooltip content="Shareable preview links">
			<button
				type="button"
				class="iikiti-editor-btn"
				onclick={() => previewLinksModalOpen.set(true)}
				data-tour="toolbar.preview-links"
				aria-label="Share preview"
			>
				<Icon name="share-2" size={18} />
			</button>
		</Tooltip>
	{/if}

	<span class="iikiti-editor-toolbar__divider" aria-hidden="true"></span>

	{#each pluginToolbarActions as action (action.id)}
		<Tooltip content={action.label}>
			<button
				type="button"
				class="iikiti-editor-btn"
				disabled={$isEditorReadOnly && !action.allowReadOnly}
				onclick={() =>
					runToolbarAction(action, {
						activeRegion: $activeRegion,
						selected: $selected,
						readOnly: $isEditorReadOnly,
						config: $editorConfig,
					})}
				data-plugin-toolbar-action={action.id}
				aria-label={action.label}
			>
				{#if action.icon}
					<Icon name={action.icon} size={18} />
				{:else}
					<span>{action.label}</span>
				{/if}
			</button>
		</Tooltip>
	{/each}

	<Tooltip content="Layers (page structure)">
		<button
			type="button"
			class="iikiti-editor-btn"
			class:active={$layersOpen}
			aria-pressed={$layersOpen}
			onclick={toggleLayers}
			data-tour="toolbar.layers"
			aria-label="Toggle layers panel"
		>
			<Icon name="layers" size={18} />
		</button>
	</Tooltip>

	<Tooltip content={dark ? 'Switch to light theme' : 'Switch to dark theme'}>
		<button
			type="button"
			class="iikiti-editor-btn"
			onclick={toggleTheme}
			data-tour="toolbar.theme"
			aria-label={dark ? 'Switch to light theme' : 'Switch to dark theme'}
		>
			<Icon name={dark ? 'moon' : 'sun'} size={18} />
		</button>
	</Tooltip>

	<span class="iikiti-editor-toolbar__spacer"></span>

	{#if supportedLocales.length > 1}
		<select
			aria-label="Content locale"
			value={activeContentLocale}
			onchange={(e) => {
				const el = e.currentTarget as HTMLSelectElement;
				switchContentLocale(el.value, el);
			}}
			style="margin-right:8px;padding:3px 6px;border-radius:5px;border:1px solid var(--ik-panel-border,#d1d5db);background:var(--ik-panel-bg,#fff);color:inherit;font-size:0.85rem;"
		>
			<option value="">Default locale</option>
			{#each supportedLocales as loc (loc)}
				<option value={loc}>{loc}</option>
			{/each}
		</select>
	{/if}

	{#if $autosaveStatus === 'saving'}
		<span class="iikiti-editor-presence__live" aria-live="polite">Saving…</span>
	{:else if $autosaveStatus === 'saved' && !$dirty}
		<span class="iikiti-editor-presence__live" aria-live="polite">Saved</span>
	{/if}

	{#if $editingMode.effectiveMode === 'exclusive'}
		<span
			class="iikiti-editor-presence__live"
			title={$lockState.status === 'acquired' ? 'Exclusive single-user lock held by you' : 'Read-only: locked by another editor'}
		>
			{$lockState.status === 'acquired' ? 'Locked (You)' : 'Read-only'}
		</span>
	{:else if $collabPeers.length > 0}
		<div class="iikiti-editor-presence" title={$collabPeers.map((p) => p.displayName || 'Collaborator').join(', ')}>
			{#each $collabPeers.slice(0, 4) as peer, idx (`${peer.userId}-${idx}`)}
				{@const safeColor = /^#[0-9a-f]{6}$/i.test(peer.color || '') ? peer.color : '#2563eb'}
				<span class="iikiti-editor-presence__dot" style="background:{safeColor};">
					{(peer.displayName || 'C').slice(0, 1).toUpperCase()}
				</span>
			{/each}
			{#if $collabPeers.length > 4}
				<span class="iikiti-editor-presence__more">+{$collabPeers.length - 4}</span>
			{/if}
		</div>
	{:else if $collabStatus === 'connected'}
		<span class="iikiti-editor-presence__live" title="Realtime collaboration connected">Live</span>
	{:else if $collabStatus === 'polling'}
		<span class="iikiti-editor-presence__live" title="COLLAB_WS_URL is not configured; using polling presence without live block sync">Polling (no live sync)</span>
	{/if}

	<a
		class="iikiti-editor-toolbar__link"
		href={typeof window !== 'undefined' ? window.location.pathname : '/'}
		target="_blank"
		rel="noopener noreferrer"
	>
		<Icon name="external-link" size={14} />
		<span>View live</span>
	</a>
</div>

<style>
	.iikiti-editor-toolbar {
		display: flex;
		align-items: center;
		gap: 2px;
		height: 52px;
		padding: 4px 10px;
		background: color-mix(in srgb, var(--ik-panel-bg, #ffffff) 94%, transparent);
		backdrop-filter: blur(6px);
		border-bottom: 1px solid var(--ik-panel-border, #e5e7eb);
		color: var(--ik-panel-text, #111827);
	}

	.iikiti-editor-btn {
		position: relative;
		display: inline-flex;
		align-items: center;
		justify-content: center;
		width: 40px;
		height: 40px;
		padding: 0;
		border: none;
		border-radius: 6px;
		background: transparent;
		color: inherit;
		cursor: pointer;
		transition:
			background-color 0.12s ease,
			color 0.12s ease,
			opacity 0.12s ease;
	}

	.iikiti-editor-btn:hover:not(:disabled),
	.iikiti-editor-btn.active,
	.iikiti-editor-btn:focus-visible {
		background: color-mix(in srgb, var(--ik-panel-text, #111827) 10%, transparent);
	}

	.iikiti-editor-btn:active:not(:disabled) {
		background: color-mix(in srgb, var(--ik-panel-text, #111827) 16%, transparent);
	}

	.iikiti-editor-btn:disabled {
		opacity: 0.35;
		cursor: default;
	}

	.iikiti-editor-btn--primary {
		color: var(--ik-accent, #a6613c);
	}

	.iikiti-editor-btn--primary:hover:not(:disabled),
	.iikiti-editor-btn--primary:focus-visible {
		background: color-mix(in srgb, var(--ik-accent, #a6613c) 14%, transparent);
		color: var(--ik-accent-hover, #945231);
	}

	/* Unsaved-changes indicator on the save-draft button. */
	.iikiti-editor-btn[data-dirty='true']::after {
		content: '';
		position: absolute;
		top: 5px;
		right: 5px;
		width: 6px;
		height: 6px;
		border-radius: 50%;
		background: var(--ik-accent, #a6613c);
	}

	.iikiti-editor-toolbar__divider {
		width: 1px;
		height: 20px;
		margin: 0 6px;
		background: var(--ik-panel-border, #e5e7eb);
	}

	.iikiti-editor-toolbar__spacer {
		flex: 1;
	}

	.iikiti-editor-presence {
		display: inline-flex;
		align-items: center;
		gap: 4px;
		margin-right: 8px;
	}
	.iikiti-editor-presence__dot {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		width: 24px;
		height: 24px;
		border-radius: 999px;
		color: #fff;
		font-size: 0.75rem;
		font-weight: 700;
	}
	.iikiti-editor-presence__more,
	.iikiti-editor-presence__live {
		font-size: 0.78rem;
		color: var(--ik-panel-text-muted, #6b7280);
		margin-right: 6px;
	}

	.iikiti-editor-toolbar__link {
		display: inline-flex;
		align-items: center;
		gap: 5px;
		height: 40px;
		padding: 0 10px;
		border-radius: 6px;
		color: var(--ik-panel-text-muted, #6b7280);
		text-decoration: none;
		font-size: 1rem;
		transition:
			background-color 0.12s ease,
			color 0.12s ease;
	}

	.iikiti-editor-toolbar__link:hover,
	.iikiti-editor-toolbar__link:focus-visible {
		background: color-mix(in srgb, var(--ik-panel-text, #111827) 10%, transparent);
		color: var(--ik-panel-text, #111827);
	}
</style>
