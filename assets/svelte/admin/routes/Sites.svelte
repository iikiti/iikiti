<script lang="ts">
	import { onMount } from 'svelte';
	import DataTable from '$components/DataTable.svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';
	import SiteBlueprintWizardModal, { type BlueprintItem, type ProvisionResult } from '../components/SiteBlueprintWizardModal.svelte';
	import { startBlueprintAdminTour } from '../lib/blueprintTours';
	import type { PagedResult, SiteResource } from '$types/index';

	interface Props {
		api: any;
		debug?: boolean;
	}

	let { api, debug = false }: Props = $props();

	let sites: PagedResult<SiteResource> | null = $state(null);
	let blueprints: BlueprintItem[] = $state([]);
	let canCreateSite = $state(false);
	let loading = $state(true);
	let error: string | null = $state(null);
	let wizardOpen = $state(false);
	let lastCreated: { result: ProvisionResult; blueprint: BlueprintItem } | null = $state(null);

	const columns = [
		{ key: 'id', label: 'ID' },
		{ key: 'domain', label: 'Domain' },
		{ key: 'name', label: 'Name' },
	];

	function maybeOpenWizardFromHash(): void {
		if (typeof window === 'undefined') {
			return;
		}
		if (window.location.hash.includes('wizard=blueprint') && canCreateSite && blueprints.length > 0) {
			wizardOpen = true;
			const cleanHash = window.location.hash.split('?', 1)[0];
			window.history.replaceState({}, '', `${window.location.pathname}${window.location.search}${cleanHash}`);
		}
	}

	async function load() {
		loading = true;
		error = null;
		try {
			const [siteRes, blueprintRes] = await Promise.all([
				api.getSites(),
				api.request('/admin/site-blueprints').catch(() => ({ blueprints: [], canCreateSite: false })),
			]);
			sites = siteRes;
			blueprints = Array.isArray(blueprintRes?.blueprints) ? blueprintRes.blueprints : [];
			canCreateSite = Boolean(blueprintRes?.canCreateSite);
		} catch (e: any) {
			error = e.message ?? 'Failed to load sites';
		} finally {
			loading = false;
		}
	}

	function handleCreated(result: ProvisionResult, blueprint: BlueprintItem) {
		lastCreated = { result, blueprint };
		void api
			.getSites()
			.then((res: PagedResult<SiteResource>) => {
				sites = res;
			})
			.catch(() => {});
	}

	onMount(() => {
		const onHashChange = () => maybeOpenWizardFromHash();
		window.addEventListener('hashchange', onHashChange);
		void load().then(() => {
			maybeOpenWizardFromHash();
		});
		return () => {
			window.removeEventListener('hashchange', onHashChange);
		};
	});
</script>

<PageHeader title="Sites" description="Manage site configurations, domain mappings, and curated starter site blueprints.">
	{#snippet actions()}
		{#if lastCreated}
			<button
				type="button"
				class="admin-btn admin-btn-secondary admin-btn-md"
				onclick={() => lastCreated && startBlueprintAdminTour(lastCreated.blueprint, lastCreated.result.editorUrl)}
			>
				Replay Onboarding Tour
			</button>
		{/if}
		{#if canCreateSite && blueprints.length > 0}
			<button type="button" class="admin-btn admin-btn-primary admin-btn-md" onclick={() => (wizardOpen = true)}>
				Create Site from Blueprint
			</button>
		{/if}
	{/snippet}
</PageHeader>

{#if error}
	<ErrorBoundary message={error} onRetry={load} />
{:else if loading}
	<LoadingState label="Loading sites…" />
{:else if sites && sites.totalItems === 0 && canCreateSite && blueprints.length > 0}
	<div class="admin-card mx-auto max-w-2xl p-8 text-center">
		<h2 class="text-lg font-semibold text-text">Launch your first site</h2>
		<p class="mt-2 text-sm text-text-muted">Start quickly from a curated blueprint — Blog, Corporate, Intranet, Storefront, or Documentation Portal — complete with starter pages, menus, content types, and a guided tour.</p>
		<button type="button" class="admin-btn admin-btn-primary admin-btn-md mt-5" onclick={() => (wizardOpen = true)}>
			Create Site from Blueprint
		</button>
	</div>
{:else}
	<DataTable
		data={sites ?? { members: [], totalItems: 0, itemsPerPage: 25, currentPage: 1 }}
		{columns}
	/>
{/if}

{#if wizardOpen}
	<SiteBlueprintWizardModal
		{api}
		{blueprints}
		onClose={() => (wizardOpen = false)}
		onCreated={handleCreated}
	/>
{/if}
