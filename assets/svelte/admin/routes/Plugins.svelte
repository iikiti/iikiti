<script lang="ts">
	import { onMount } from 'svelte';
	import DataTable from '$components/DataTable.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import PluginInstallPreviewModal from './plugins/PluginInstallPreviewModal.svelte';
	import type { PagedResult, PluginResource } from '$types/index';

	interface Props {
		api: any;
		debug?: boolean;
	}

	let { api, debug = false }: Props = $props();

	let plugins: PagedResult<PluginResource> | null = $state(null);
	let loading = $state(true);
	let error: string | null = $state(null);
	let statusMessage: string | null = $state(null);
	let previewSlug: string | null = $state(null);

	const columns = [
		{ key: 'name', label: 'Name' },
		{ key: 'slug', label: 'Slug' },
		{ key: 'primaryCategory', label: 'Primary Category' },
		{ key: 'kind', label: 'Kind', render: (val: any) => (val === 'theme' ? 'Theme' : 'Plugin') },
		{ key: 'version', label: 'Version' },
		{ key: 'state', label: 'State' },
		{
			key: 'active',
			label: 'Active',
			render: (val: any, row: any) => (val || row?.enabled ? 'Yes' : 'No'),
		},
	];

	async function load() {
		loading = true;
		error = null;
		try {
			plugins = await api.request('/admin/plugins');
			if (plugins && !plugins.members) {
				plugins = api.parsePaged(plugins);
			}
		} catch (e: any) {
			error = e.message ?? 'Failed to load plugins';
		} finally {
			loading = false;
		}
	}

	onMount(load);
</script>

<div class="flex items-center justify-between gap-4 mb-4">
	<PageHeader title="Plugins" description="Manage installed plugins and themes or browse the marketplace." />
	<a href="#/plugins/store" class="px-4 py-2 rounded-lg bg-primary text-white text-sm font-medium whitespace-nowrap">
		Browse Marketplace
	</a>
</div>

{#if statusMessage}
	<div class="mb-4 p-3 rounded-lg bg-success-subtle text-success text-sm">{statusMessage}</div>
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
				previewSlug = row.slug;
				return;
			}
			window.location.hash = `#/settings?scope=site&namespace=plugin.${encodeURIComponent(row.slug)}`;
		}}
	/>
{/if}

{#if previewSlug}
	<PluginInstallPreviewModal
		{api}
		slug={previewSlug}
		mode="enable"
		onClose={() => (previewSlug = null)}
		onSuccess={(msg) => {
			previewSlug = null;
			statusMessage = msg;
			load();
		}}
	/>
{/if}
