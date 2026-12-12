<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import HealthOverviewTab from './ops/HealthOverviewTab.svelte';
	import MaintenanceModeTab from './ops/MaintenanceModeTab.svelte';
	import DlqConsoleTab from './ops/DlqConsoleTab.svelte';
	import AlertsPartitionsTab from './ops/AlertsPartitionsTab.svelte';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	type TabKey = 'health' | 'maintenance' | 'dlq' | 'alerts';
	let activeTab = $state<TabKey>('maintenance');
	let initialized = $state(false);
	let isAdmin = $state(false);
	let loadingHealth = $state(false);
	let loadError = $state<string | null>(null);
	let health = $state<any>(null);
	let maintenanceData = $state<{
		canManageGlobal: boolean;
		global: any;
		sites: any[];
	}>({
		canManageGlobal: false,
		global: null,
		sites: [],
	});

	onMount(() => {
		void loadAll();
	});

	async function loadAll() {
		loadError = null;
		await loadMaintenance();
		if (maintenanceData.canManageGlobal) {
			isAdmin = true;
			if (!initialized) {
				activeTab = 'health';
			}
			await loadHealth();
		}
		initialized = true;
	}

	async function loadMaintenance() {
		try {
			const res = await api.get('/admin/ops/maintenance');
			maintenanceData = {
				canManageGlobal: Boolean(res.canManageGlobal),
				global: res.global ?? null,
				sites: Array.isArray(res.sites) ? res.sites : [],
			};
		} catch (e: any) {
			loadError = e?.message ?? 'Failed to load maintenance configuration.';
		}
	}

	async function loadHealth() {
		loadingHealth = true;
		try {
			health = await api.get('/admin/ops/health?windowDays=30');
		} catch (e: any) {
			health = null;
			loadError = e?.message ?? 'Failed to load system health diagnostics.';
		} finally {
			loadingHealth = false;
		}
	}
</script>

<div class="space-y-6">
	<div>
		<h1 class="text-2xl font-bold tracking-tight">Operations &amp; Health</h1>
		<p class="text-sm text-gray-500 dark:text-gray-400">
			Manage global &amp; per-site maintenance/read-only mode, readiness probes, Messenger DLQ, PostgreSQL partitions, and expiring credentials.
		</p>
	</div>

	{#if loadError}
		<div role="alert" class="p-3 rounded-md text-sm bg-red-50 text-red-800 border border-red-200 dark:bg-red-900/30 dark:text-red-200">
			{loadError}
		</div>
	{/if}

	{#if !initialized}
		<p class="text-sm text-gray-500">Loading operations console…</p>
	{:else}
		<div role="tablist" aria-label="Operations Console Sections" class="border-b border-gray-200 dark:border-gray-700 flex flex-wrap gap-2">
			{#if isAdmin}
				<button
					type="button"
					role="tab"
					aria-selected={activeTab === 'health'}
					class={`px-3 py-2 text-sm font-medium border-b-2 -mb-px ${activeTab === 'health' ? 'border-blue-600 text-blue-600' : 'border-transparent text-gray-500 hover:text-gray-700'}`}
					onclick={() => (activeTab = 'health')}
				>
					Health &amp; Probes
				</button>
			{/if}
			<button
				type="button"
				role="tab"
				aria-selected={activeTab === 'maintenance'}
				class={`px-3 py-2 text-sm font-medium border-b-2 -mb-px ${activeTab === 'maintenance' ? 'border-blue-600 text-blue-600' : 'border-transparent text-gray-500 hover:text-gray-700'}`}
				onclick={() => (activeTab = 'maintenance')}
			>
				Maintenance &amp; Read-Only
			</button>
			{#if isAdmin}
				<button
					type="button"
					role="tab"
					aria-selected={activeTab === 'dlq'}
					class={`px-3 py-2 text-sm font-medium border-b-2 -mb-px ${activeTab === 'dlq' ? 'border-blue-600 text-blue-600' : 'border-transparent text-gray-500 hover:text-gray-700'}`}
					onclick={() => (activeTab = 'dlq')}
				>
					Failed Queue (DLQ){health?.dlq?.count ? ` (${health.dlq.count})` : ''}
				</button>
				<button
					type="button"
					role="tab"
					aria-selected={activeTab === 'alerts'}
					class={`px-3 py-2 text-sm font-medium border-b-2 -mb-px ${activeTab === 'alerts' ? 'border-blue-600 text-blue-600' : 'border-transparent text-gray-500 hover:text-gray-700'}`}
					onclick={() => (activeTab = 'alerts')}
				>
					Partitions &amp; Alerts
				</button>
			{/if}
		</div>

		<div role="tabpanel">
			{#if activeTab === 'health' && isAdmin}
				<HealthOverviewTab {health} loading={loadingHealth} onRefresh={loadHealth} />
			{:else if activeTab === 'maintenance'}
				<MaintenanceModeTab
					{api}
					canManageGlobal={maintenanceData.canManageGlobal}
					globalPolicy={maintenanceData.global}
					sitePolicies={maintenanceData.sites}
					onSaved={() => {
						void loadMaintenance();
						if (isAdmin) void loadHealth();
					}}
				/>
			{:else if activeTab === 'dlq' && isAdmin}
				<DlqConsoleTab {api} onChanged={loadHealth} />
			{:else if activeTab === 'alerts' && isAdmin}
				<AlertsPartitionsTab
					{api}
					partitions={health?.partitions ?? null}
					alerts={health?.alerts ?? []}
					onRefresh={loadHealth}
				/>
			{/if}
		</div>
	{/if}
</div>
