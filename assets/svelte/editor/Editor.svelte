<script lang="ts">
	import { onMount, onDestroy, mount, unmount } from 'svelte';
	import { get } from 'svelte/store';
	import { regions, init, layersOpen, activeRegion, select, selected, addBlockDialog, authHeader, contentReplacedNotice, currentEpoch, currentVersion, reloadEditorLatest, previewLinksModalOpen, tree, editorSettings, applyRemoteTree, applyRemoteVersion, applyRemoteSettingsVersion, cancelAutosave } from './state';
	import { notifications } from '$framework/notifications.js';
	import Region from './Region.svelte';
	import LayerMenu from './LayerMenu.svelte';
	import AddBlockDialog from './AddBlockDialog.svelte';
	import SaveReusableBlockDialog from './SaveReusableBlockDialog.svelte';
	import LayoutDialog from './LayoutDialog.svelte';
	import PreviewLinksModal from './PreviewLinksModal.svelte';
	import HeadlessPreviewFrame from './HeadlessPreviewFrame.svelte';
	import Toolbar from './Toolbar.svelte';
	import SettingsSidebar from './SettingsSidebar.svelte';
	import TourPopover from '$components/TourPopover.svelte';
	import NotificationCenter from '$components/NotificationCenter.svelte';
	import { bars } from '$framework/chrome/bars.js';
	import { loader } from '$framework/loader.js';
	import { registerAction } from '$framework/tour.js';
	import { registerAndMaybeStartEditorBlueprintTour } from './blueprintTours';
	import { registerCoreSidebar } from './coreSidebar.js';
	import { setActiveSection, setSidebarMode, getSidebarPanel } from './extensions.js';
	import { registerCoreBlockActions, handleDeleteKey } from './coreBlockActions.js';
	import { installToolbarApi } from './toolbarActions.js';
	import { installPrePublishApi } from './prePublishHooks.js';
	import { installDocumentApi } from './state';
	import { connectCollab, disconnectCollab, leaveCollabRoom, retryRoomConnection, takeoverEditorLock, lockState, isEditorReadOnly, installCollabApi } from './collab.js';

	export interface Props {
		config: Record<string, unknown>;
	}

	let { config }: Props = $props();
	let blockTypesList: Array<Record<string, unknown>> = [];
	let toolbarApp: ReturnType<typeof mount> | null = null;
	let toolbarBar: { destroy(): void } | null = null;
	let sidebarApp: ReturnType<typeof mount> | null = null;
	let sidebarBar: { destroy(): void } | null = null;
	let cancelBlueprintTour: (() => void) | null = null;
	let sidebarSide = $state(initialSide());
	let destroyed = false;
	let previewSurface = $state<'canvas' | 'headless'>('canvas');
	const headlessPreviewUrl = $derived(typeof config.headlessPreviewUrl === 'string' ? config.headlessPreviewUrl : '');
	const headlessPreviewOrigin = $derived(
		headlessPreviewUrl ? (() => { try { return new URL(headlessPreviewUrl).origin; } catch { return ''; } })() : ''
	);

	const SIDES = ['left', 'right', 'top', 'bottom'];

	const mainRegionId = $derived($regions.find((r) => r.role === 'main')?.id ?? null);

	function initialSide(): string {
		try {
			const s = localStorage.getItem('iikiti.editor.sidebar.side');
			if (s && SIDES.includes(s)) return s;
		} catch {
			/* storage unavailable */
		}
		return 'left';
	}

	function mountSidebar(side: string) {
		if (sidebarApp) unmount(sidebarApp);
		sidebarApp = null;
		sidebarBar?.destroy();
		sidebarBar = null;

		const bar = bars.register(null, {
			id: 'iikiti-editor-settings',
			side: side as 'left' | 'right' | 'top' | 'bottom',
			order: 0,
			sticky: true,
			resizable: true,
			size: 300,
			minSize: 240,
			maxSize: 480,
		});
		if (bar) {
			sidebarBar = bar;
			sidebarApp = mount(SettingsSidebar, { target: bar.el, props: { side, onFlip: flipSide, config } });
		}
	}

	function setSide(side: string) {
		sidebarSide = side;
		try {
			localStorage.setItem('iikiti.editor.sidebar.side', side);
		} catch {
			/* storage unavailable */
		}
		mountSidebar(side);
	}

	function flipSide() {
		const next = SIDES[(SIDES.indexOf(sidebarSide) + 1) % SIDES.length];
		setSide(next);
	}

	let takingOver = $state(false);

	async function handleTakeover() {
		if (takingOver) return;
		takingOver = true;
		try {
			const res = await takeoverEditorLock(config);
			if (!res.ok) {
				notifications.notify({ message: res.error ?? 'Could not take over editing lock.', type: 'error' });
				return;
			}
			const localVersion = get(currentVersion);
			if ((res.version && res.version > localVersion) || (res.epoch !== undefined && res.epoch !== get(currentEpoch))) {
				reloadEditorLatest();
				return;
			}
			notifications.notify({ message: 'You now hold the exclusive editing lock.', type: 'success' });
		} finally {
			takingOver = false;
		}
	}

	function handlePageHide() {
		leaveCollabRoom(config);
	}

	function activateRegion(id: string) {
		if ($isEditorReadOnly) return;
		activeRegion.set(id);
		select(null);
	}

	async function loadPluginEditorUis() {
		const plugins = (config['plugins'] as Array<Record<string, unknown>> | undefined) ?? [];
		for (const plugin of plugins) {
			const ui = plugin['editor_ui'] as Record<string, unknown> | undefined;
			const entry = ui?.['entry'];
			if (typeof entry !== 'string' || '' === entry) continue;
			const slug = String(plugin['slug'] ?? '');
			const url = /^(https?:)?\/\//.test(entry) || entry.startsWith('/')
				? entry
				: `/admin-plugins/${encodeURIComponent(slug)}/${entry.replace(/^\.?\//, '')}`;
			try {
				if (typeof ui?.['css'] === 'string' && ui['css']) {
					await loader.loadStyle(
						ui['css'].startsWith('/') ? ui['css'] : `/admin-plugins/${encodeURIComponent(slug)}/${ui['css']}`,
					);
				}
				await import(/* webpackIgnore: true */ /* @vite-ignore */ url);
			} catch {
				/* a plugin editor UI bundle failing to load must not break the editor */
			}
		}
	}

	onMount(async () => {
		// Register the editor top bar with the viewport-bars standard first so the
		// (sticky) slot pushes the page content down from the earliest possible
		// frame. Order -100 keeps the toolbar closest to the viewport edge.
		const bar = bars.register(null, {
			id: 'iikiti-editor-toolbar',
			side: 'top',
			order: -100,
			sticky: true,
			resizable: false,
		});
		if (bar) {
			toolbarBar = bar;
			toolbarApp = mount(Toolbar, { target: bar.el });
		}

		// Core sidebar (tabs + field controls) registers through the same API
		// plugins use, then plugin editor UI bundles may extend it.
		registerCoreSidebar();
		mountSidebar(sidebarSide);
		// Core block actions (copy / paste / delete) use the same registry plugins do.
		registerCoreBlockActions();
		installToolbarApi();
		installPrePublishApi();
		installDocumentApi();
		installCollabApi();

		// Delete removes the selected block (see coreBlockActions.handleDeleteKey).
		window.addEventListener('keydown', handleDeleteKey);

		// Tour actions the editor contributes (the framework provides the rest).
		registerAction('sidebar.tab', (action) => setActiveSection(String(action?.value ?? 'content')));
		registerAction('sidebar.side', (action) => {
			const value = String(action?.value ?? '');
			if (SIDES.includes(value)) setSide(value);
		});
		registerAction('open', (action) => {
			if (action?.target === 'layers') layersOpen.set(true);
		});

		const token = config['apiToken'] as string | undefined;
		let res: Response;
		try {
			res = await fetch(`${config['apiBase'] ?? '/api'}/editor/context`, {
				credentials: 'include',
				headers: authHeader(token),
			});
		} catch {
			if (!destroyed) {
				notifications.notify({ message: 'Network error while loading editor context.', type: 'error' });
			}
			return;
		}
		if (destroyed) return;
		if (!res.ok) {
			notifications.notify({ message: `Failed to load editor context (${res.status}).`, type: 'error' });
			return;
		}
		const data = (await res.json().catch(() => ({ blockTypes: [] }))) as {
			blockTypes?: Array<Record<string, unknown>>;
			iconSvgs?: Record<string, string>;
			iconGlyphs?: Record<string, string>;
		};
		if (destroyed) return;
		blockTypesList = data.blockTypes ?? [];
		// Icon markup is server-generated; the canvas reads it from config (see state.js iconSvgs).
		init({ ...config, iconSvgs: data.iconSvgs ?? {}, iconGlyphs: data.iconGlyphs ?? {} }, blockTypesList);

		await loadPluginEditorUis();
		if (destroyed) return;

		const requestedPanel = typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('panel') : null;
		if (requestedPanel && (['settings', 'history', 'publishing'].includes(requestedPanel) || getSidebarPanel(requestedPanel))) {
			setSidebarMode(requestedPanel);
		}

		window.addEventListener('pagehide', handlePageHide);
		cancelBlueprintTour = registerAndMaybeStartEditorBlueprintTour();

		await connectCollab(
			{ ...config, blockTypes: blockTypesList },
			{
				getSelectedBlockId: () => get(selected),
				getActiveRegionId: () => get(activeRegion),
				getLocale: () => (typeof config['contentLocale'] === 'string' && config['contentLocale'] ? config['contentLocale'] : null),
				getInitialTree: () => get(tree),
				getRegionIds: () => get(regions).map((r) => r.id),
				getVersion: () => get(currentVersion),
				getSettingsVersion: () => get(editorSettings).version,
				onRemoteTree: (nextTree: Record<string, any[]>, isLocalUndo: boolean) => applyRemoteTree(nextTree, isLocalUndo),
				onRemoteVersion: (ver: number, hash: string | null) => applyRemoteVersion(ver, hash),
				onRemoteSettingsVersion: (ver: number) => applyRemoteSettingsVersion(ver),
			},
		);
	});

	onDestroy(() => {
		destroyed = true;
		cancelBlueprintTour?.();
		cancelBlueprintTour = null;
		cancelAutosave();
		window.removeEventListener('pagehide', handlePageHide);
		leaveCollabRoom(config);
		disconnectCollab();
		window.removeEventListener('keydown', handleDeleteKey);
		if (toolbarApp) unmount(toolbarApp);
		toolbarApp = null;
		toolbarBar?.destroy();
		toolbarBar = null;
		if (sidebarApp) unmount(sidebarApp);
		sidebarApp = null;
		sidebarBar?.destroy();
		sidebarBar = null;
	});
</script>

<div class="iikiti-editor" data-iikiti-editor>
	{#if $isEditorReadOnly && $lockState.status !== 'none'}
		<div class="iikiti-editor__lock-banner" role="alert" data-lock-status={$lockState.status}>
			<span>
				{#if $lockState.status === 'locked_by_self_other_tab'}
					Locked for editing by you in another browser tab. Viewing in read-only mode.
				{:else if $lockState.status === 'lost'}
					You lost the exclusive editing lock{$lockState.holder?.displayName ? ` to ${$lockState.holder.displayName}` : ''}. Reload or take over to continue editing.
				{:else}
					Locked for editing by <strong>{$lockState.holder?.displayName ?? 'another user'}</strong>. Viewing in read-only mode.
				{/if}
			</span>
			<div class="iikiti-editor__lock-actions">
				{#if $lockState.canTakeover}
					<button type="button" disabled={takingOver} onclick={handleTakeover}>
						{takingOver ? 'Taking over…' : 'Take over lock'}
					</button>
				{/if}
				<button type="button" class="secondary" onclick={() => void retryRoomConnection()}>Retry</button>
				<button type="button" class="secondary" onclick={reloadEditorLatest}>Reload latest draft</button>
			</div>
		</div>
	{/if}
	{#if $contentReplacedNotice}
		<div class="iikiti-editor__replaced-banner" role="alert">
			<span>{$contentReplacedNotice.message}</span>
			<button type="button" onclick={reloadEditorLatest}>Reload latest draft</button>
		</div>
	{/if}
	{#if headlessPreviewUrl && headlessPreviewOrigin}
		<div class="iikiti-editor__surface-switch" role="group" aria-label="Editor preview surface">
			<button type="button" aria-pressed={previewSurface === 'canvas'} class:active={previewSurface === 'canvas'} onclick={() => (previewSurface = 'canvas')}>Canvas</button>
			<button type="button" aria-pressed={previewSurface === 'headless'} class:active={previewSurface === 'headless'} onclick={() => (previewSurface = 'headless')}>Headless Preview</button>
		</div>
	{/if}
	{#if previewSurface === 'headless' && headlessPreviewUrl && headlessPreviewOrigin}
		<HeadlessPreviewFrame
			previewUrl={headlessPreviewUrl}
			allowedOrigin={headlessPreviewOrigin}
			contentId={typeof config.contextId === 'string' || typeof config.contextId === 'number' ? String(config.contextId) : ''}
			locale={typeof config.contentLocale === 'string' ? config.contentLocale : (typeof config.locale === 'string' ? config.locale : '')}
			mode={$isEditorReadOnly ? 'preview' : 'edit'}
		/>
	{:else}
	<div class="iikiti-editor__canvas" data-tour="editor.canvas">
		{#each $regions as r (r.id)}
			<div class="iikiti-region-frame" class:locked={$isEditorReadOnly || r.id !== $activeRegion} data-region={r.id}>
				<Region
					regionId={r.id}
					editable={!$isEditorReadOnly && r.id === $activeRegion}
					name={r.name || r.id}
					onActivate={activateRegion}
				/>
			</div>
		{/each}
	</div>
	{/if}

	{#if $activeRegion && mainRegionId && $activeRegion !== mainRegionId}
		<button type="button" class="iikiti-editor__back" onclick={() => activateRegion(mainRegionId)}>
			← Back to content
		</button>
	{/if}

	{#if $layersOpen}
		<LayerMenu />
	{/if}

	{#if $addBlockDialog}
		<AddBlockDialog />
	{/if}

	<SaveReusableBlockDialog />

	<LayoutDialog />

	{#if $previewLinksModalOpen}
		<PreviewLinksModal />
	{/if}

	<TourPopover />
	<NotificationCenter />
</div>

<style>
	:global(body.iikiti-editor-body [data-component="BlockEditorComponent"]) { display: none; }
	:global(body) { margin: 0; }
	.iikiti-region-frame { margin: 0 auto 16px; max-width: 1280px; }
	.iikiti-region-frame.locked { opacity: 0.85; }
	.iikiti-editor__back {
		position: fixed;
		top: calc(1rem + var(--theme-bars-top, 0px));
		left: calc(1rem + var(--theme-bars-left, 0px));
		z-index: var(--iikiti-z-shell-header);
		border: 1px solid var(--ik-panel-border, #ddd6cb);
		background: var(--ik-panel-bg, #f9f7f2);
		color: var(--ik-panel-text, #3a3830);
		border-radius: 999px;
		padding: 6px 12px;
		font-size: 1rem;
		font-weight: 600;
		cursor: pointer;
		box-shadow: 0 4px 12px rgba(0, 0, 0, 0.12);
	}
	.iikiti-editor__back:hover {
		color: var(--ik-accent-hover, #945231);
	}
	.iikiti-editor__replaced-banner {
		position: fixed;
		bottom: 16px;
		left: 50%;
		transform: translateX(-50%);
		z-index: var(--iikiti-z-modal, 1200);
		display: flex;
		align-items: center;
		gap: 12px;
		padding: 10px 16px;
		border-radius: 8px;
		background: #fef3c7;
		color: #92400e;
		border: 1px solid #f59e0b;
		box-shadow: 0 8px 24px rgba(0, 0, 0, 0.16);
	}
	.iikiti-editor__replaced-banner button {
		padding: 6px 12px;
		border-radius: 6px;
		border: 0;
		background: #92400e;
		color: #fff;
		cursor: pointer;
		font-weight: 600;
	}
	.iikiti-editor__lock-banner {
		position: sticky;
		top: var(--theme-bars-top, 52px);
		z-index: var(--iikiti-z-shell-header, 900);
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 12px;
		padding: 10px 16px;
		background: #fef2f2;
		color: #991b1b;
		border-bottom: 1px solid #fca5a5;
		font-size: 0.9rem;
	}
	.iikiti-editor__lock-actions {
		display: flex;
		align-items: center;
		gap: 8px;
	}
	.iikiti-editor__lock-banner button {
		padding: 5px 12px;
		border-radius: 6px;
		border: 0;
		background: #991b1b;
		color: #fff;
		cursor: pointer;
		font-weight: 600;
		font-size: 0.85rem;
	}
	.iikiti-editor__lock-banner button.secondary {
		background: transparent;
		color: #991b1b;
		border: 1px solid #fca5a5;
	}
	.iikiti-editor__surface-switch {
		display: inline-flex;
		gap: 4px;
		padding: 4px;
		margin: 8px 16px 0;
		border-radius: 8px;
		border: 1px solid var(--ik-panel-border, #ddd6cb);
		background: var(--ik-panel-bg, #f9f7f2);
	}
	.iikiti-editor__surface-switch button {
		padding: 4px 10px;
		border: 0;
		border-radius: 6px;
		background: transparent;
		color: var(--ik-panel-text, #3a3830);
		font-size: 0.82rem;
		font-weight: 600;
		cursor: pointer;
	}
	.iikiti-editor__surface-switch button.active {
		background: var(--ik-accent, #b0653e);
		color: #fff;
	}
</style>
