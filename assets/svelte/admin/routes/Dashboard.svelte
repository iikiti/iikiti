<script lang="ts">
	import { onMount } from 'svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';

	interface Props {
		api: any;
		debug?: boolean;
	}

	let { api, debug = false }: Props = $props();

	let summary: Record<string, any> | null = $state(null);
	let canCreateFromBlueprint = $state(false);
	let loading = $state(true);
	let error: string | null = $state(null);

	async function load() {
		loading = true;
		try {
			const [users, roles, siteGroups, blueprintsRes] = await Promise.all([
				api.getUsers(),
				api.getRoles(),
				api.getSiteGroups(),
				api.request('/admin/site-blueprints').catch(() => ({ blueprints: [], canCreateSite: false })),
			]);
			summary = {
				userCount: users.totalItems,
				roleCount: roles.length,
				siteGroupCount: siteGroups.totalItems,
			};
			canCreateFromBlueprint = Boolean(blueprintsRes?.canCreateSite) && Array.isArray(blueprintsRes?.blueprints) && blueprintsRes.blueprints.length > 0;
		} catch (e: any) {
			error = e.message ?? 'Failed to load dashboard';
		} finally {
			loading = false;
		}
	}

	onMount(load);
</script>

<PageHeader title="Dashboard" description="System overview and quick actions." />

{#if error}
	<ErrorBoundary message={error} onRetry={load} />
{:else if loading}
	<LoadingState label="Loading dashboard…" />
{:else if summary}
	<div class="grid grid-cols-1 md:grid-cols-3 gap-4">
		<div class="admin-card p-4">
			<span class="text-2xl font-bold text-accent">{summary.userCount}</span>
			<p class="text-sm text-text-muted">Users</p>
		</div>
		<div class="admin-card p-4">
			<span class="text-2xl font-bold text-accent">{summary.roleCount}</span>
			<p class="text-sm text-text-muted">Roles</p>
		</div>
		<div class="admin-card p-4">
			<span class="text-2xl font-bold text-accent">{summary.siteGroupCount}</span>
			<p class="text-sm text-text-muted">Site Groups</p>
		</div>
	</div>

	{#if canCreateFromBlueprint}
		<div class="admin-card mt-4 flex flex-wrap items-center justify-between gap-4 p-4">
			<div>
				<h2 class="text-base font-semibold text-text">Starter Site Blueprints</h2>
				<p class="text-sm text-text-muted">Launch a new Blog, Corporate, Intranet, Storefront, or Docs Portal site in one click.</p>
			</div>
			<a class="admin-btn admin-btn-primary admin-btn-md" href="#/sites?wizard=blueprint">Create Site from Blueprint</a>
		</div>
	{/if}
{/if}
