<script lang="ts">
	import { onMount } from 'svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import PluginInstallPreviewModal from './plugins/PluginInstallPreviewModal.svelte';
	import ExternalPluginInstallModal from './plugins/ExternalPluginInstallModal.svelte';
	import ExternalPluginSourceModal from './plugins/ExternalPluginSourceModal.svelte';
	import type { PagedResult, PluginResource } from '$types/index';

	interface Props {
		api: any;
		debug?: boolean;
	}

	let { api, debug = false }: Props = $props();

	let plugins: PagedResult<PluginResource> | null = $state(null);
	let externalSourcesEnabled = $state(false);
	let loading = $state(true);
	let checkingUpdates = $state(false);
	let error: string | null = $state(null);
	let statusMessage: string | null = $state(null);
	let previewSlug: string | null = $state(null);
	let previewMode: 'install' | 'update' | 'enable' = $state('enable');
	let previewInitialData: any = $state(null);
	let externalInstallPayload: {
		provider: 'git' | 'archive_upload';
		source: Record<string, any>;
		credentials: Record<string, any> | null;
	} | null = $state(null);
	let showExternalInstallModal = $state(false);
	let externalSettingsSlug: string | null = $state(null);

	const hasExternalPlugins = $derived.by(() => {
		const members = (plugins?.members ?? []) as any[];
		return members.some((p) => p?.unmonitoredExternal === true);
	});

	function formatSourceCell(val: any, row: any): string {
		if (val === 'external_git') {
			if (row?.externalSource?.lastCheckError) return 'Git (Unmonitored) · Check Error';
			if (row?.externalSource?.hasUpdateAvailable) return 'Git (Unmonitored) · Update Available';
			if (row?.externalSource?.blockedMajorVersion) return `Git (Unmonitored) · v${row.externalSource.blockedMajorVersion} blocked`;
			return 'Git (Unmonitored)';
		}
		if (val === 'external_archive') return 'ZIP (Unmonitored)';
		return String(val ?? 'manual');
	}

	const columns: DataTableColumn[] = $derived([
		{ key: 'name', label: 'Name' },
		{ key: 'slug', label: 'Slug' },
		{ key: 'primaryCategory', label: 'Primary Category' },
		{ key: 'kind', label: 'Kind', render: (val: any) => (val === 'theme' ? 'Theme' : 'Plugin') },
		{ key: 'version', label: 'Version' },
		{ key: 'source', label: 'Source', render: formatSourceCell },
		{ key: 'state', label: 'State', render: (val: any) => String(val ?? '').replaceAll('_', ' ') },
		{
			key: 'active',
			label: 'Active',
			render: (val: any, row: any) => (val || row?.enabled ? 'Yes' : 'No'),
		},
		{ key: 'actions', label: 'Actions', cell: actionsCell },
	]);

	async function load() {
		loading = true;
		error = null;
		try {
			const [pluginsRes, configRes] = await Promise.all([
				api.request('/admin/plugins'),
				api.request('/admin/plugins/external/config').catch(() => null),
			]);
			plugins = pluginsRes && !pluginsRes.members ? api.parsePaged(pluginsRes) : pluginsRes;
			if (typeof configRes?.externalSourcesEnabled === 'boolean') {
				externalSourcesEnabled = configRes.externalSourcesEnabled;
			} else {
				const members = (plugins?.members ?? []) as any[];
				externalSourcesEnabled = members.some((p) => p?.externalSourcesEnabled === true);
			}
		} catch (e: any) {
			error = e.message ?? 'Failed to load plugins';
		} finally {
			loading = false;
		}
	}

	async function checkExternalUpdates() {
		checkingUpdates = true;
		error = null;
		statusMessage = null;
		try {
			const res = await api.request('/admin/plugins/external/check-updates', {
				method: 'POST',
				body: JSON.stringify({}),
			});
			statusMessage = res?.message ?? 'Checked external plugins for updates.';
			await load();
		} catch (e: any) {
			error = e?.body?.message ?? e?.message ?? 'Failed to check external plugin updates.';
		} finally {
			checkingUpdates = false;
		}
	}

	function openUpdatePreview(slug: string) {
		statusMessage = null;
		previewSlug = slug;
		previewMode = 'update';
		previewInitialData = null;
		externalInstallPayload = null;
	}

	function openEnablePreview(slug: string) {
		statusMessage = null;
		previewSlug = slug;
		previewMode = 'enable';
		previewInitialData = null;
		externalInstallPayload = null;
	}

	function openSettings(slug: string) {
		window.location.hash = `#/settings?scope=site&namespace=plugin.${encodeURIComponent(slug)}`;
	}

	function closePreview() {
		previewSlug = null;
		previewInitialData = null;
		externalInstallPayload = null;
		previewMode = 'enable';
	}

	onMount(load);
</script>

{#snippet actionsCell(row: any)}
	<div class="flex flex-wrap items-center gap-1.5">
		{#if row?.externalSource?.hasUpdateAvailable}
			<button
				type="button"
				class="admin-btn-primary admin-btn-sm"
				onclick={(e) => {
					e.stopPropagation();
					openUpdatePreview(row.slug);
				}}
			>
				Update
			</button>
		{/if}
		{#if row?.unmonitoredExternal}
			<button
				type="button"
				class="admin-btn-secondary admin-btn-sm"
				onclick={(e) => {
					e.stopPropagation();
					externalSettingsSlug = row.slug;
				}}
			>
				Source
			</button>
		{/if}
		{#if !row?.active && !row?.enabled}
			<button
				type="button"
				class="admin-btn-secondary admin-btn-sm"
				onclick={(e) => {
					e.stopPropagation();
					openEnablePreview(row.slug);
				}}
			>
				Enable
			</button>
		{:else}
			<button
				type="button"
				class="admin-btn-ghost admin-btn-sm"
				onclick={(e) => {
					e.stopPropagation();
					openSettings(row.slug);
				}}
			>
				Settings
			</button>
		{/if}
	</div>
{/snippet}

<div class="flex flex-wrap items-center justify-between gap-4 mb-4">
	<PageHeader title="Plugins" description="Manage installed plugins and themes or browse the marketplace." />
	<div class="flex flex-wrap items-center gap-2">
		{#if hasExternalPlugins}
			<button
				type="button"
				class="admin-btn-secondary admin-btn-md whitespace-nowrap disabled:opacity-50"
				onclick={checkExternalUpdates}
				disabled={checkingUpdates || !externalSourcesEnabled}
			>
				{checkingUpdates ? 'Checking…' : 'Check External Updates'}
			</button>
		{/if}
		<button
			type="button"
			class="admin-btn-secondary admin-btn-md whitespace-nowrap disabled:opacity-50"
			onclick={() => {
				statusMessage = null;
				showExternalInstallModal = true;
			}}
			aria-disabled={!externalSourcesEnabled}
			title={externalSourcesEnabled ? 'Install a custom or third-party plugin outside the store' : 'Disabled on server — set PLUGIN_ALLOW_EXTERNAL_SOURCES=true'}
		>
			Install External / Custom
		</button>
		<a href="#/plugins/store" class="admin-btn-primary admin-btn-md whitespace-nowrap">
			Browse Marketplace
		</a>
	</div>
</div>

{#if !loading && !externalSourcesEnabled}
	<p class="mb-3 text-xs text-text-muted">
		External/custom plugin installation is disabled on this server (set <code>PLUGIN_ALLOW_EXTERNAL_SOURCES=true</code> to enable).
	</p>
{/if}

{#if statusMessage}
	<div class="mb-4 p-3 rounded-lg bg-success-subtle text-text border border-success/40 text-sm flex items-center justify-between gap-2" role="status">
		<span>{statusMessage}</span>
		<button type="button" class="admin-btn-ghost admin-btn-sm" aria-label="Dismiss message" onclick={() => (statusMessage = null)}>✕</button>
	</div>
{/if}

{#if error}
	<ErrorBoundary message={error} onRetry={load} />
{:else if loading}
	<LoadingState label="Loading plugins…" />
{:else if plugins}
	<DataTable
		data={plugins ?? { members: [], totalItems: 0, itemsPerPage: 25, currentPage: 1 }}
		{columns}
		onRowClick={(row: any) => {
			if (!row?.slug) return;
			if (!row.active && !row.enabled) {
				openEnablePreview(row.slug);
				return;
			}
			openSettings(row.slug);
		}}
	/>
{/if}

{#if showExternalInstallModal}
	<ExternalPluginInstallModal
		{api}
		{externalSourcesEnabled}
		onClose={() => (showExternalInstallModal = false)}
		onPreviewReady={({ provider, mode, preview, source, credentials }) => {
			showExternalInstallModal = false;
			previewSlug = preview?.manifest?.slug ?? 'external-plugin';
			previewMode = mode;
			previewInitialData = preview;
			externalInstallPayload = { provider, source, credentials };
		}}
	/>
{/if}

{#if externalSettingsSlug}
	<ExternalPluginSourceModal
		{api}
		slug={externalSettingsSlug}
		onClose={() => (externalSettingsSlug = null)}
		onSaved={(msg) => {
			externalSettingsSlug = null;
			statusMessage = msg;
			load();
		}}
		onRequestUpdate={(slug) => {
			externalSettingsSlug = null;
			openUpdatePreview(slug);
		}}
	/>
{/if}

{#if previewSlug}
	<PluginInstallPreviewModal
		{api}
		slug={previewSlug}
		mode={previewMode}
		initialPreview={previewInitialData}
		externalInstall={externalInstallPayload}
		onClose={closePreview}
		onSuccess={(msg) => {
			closePreview();
			statusMessage = msg;
			load();
		}}
	/>
{/if}
