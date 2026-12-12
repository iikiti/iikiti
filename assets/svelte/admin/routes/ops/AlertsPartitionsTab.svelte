<script lang="ts">
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
		partitions: {
			supported: boolean;
			status: string;
			quarters: string[];
			expectedCount: number;
			presentCount: number;
			missingCount: number;
			missing: Array<{
				table: string;
				siteId: string;
				siteDomain: string;
				quarter: string;
				partitionName: string;
				severity: string;
			}>;
		} | null;
		alerts: Array<{
			id: string;
			category: string;
			severity: string;
			title: string;
			summary: string;
			resourceType: string;
			siteId: number | string | null;
			expiresAt: string | null;
			actionPath: string | null;
		}>;
		onRefresh: () => void;
	}

	let { api, partitions, alerts, onRefresh }: Props = $props();

	let ensuring = $state(false);
	let feedback = $state<{ type: 'ok' | 'err'; text: string } | null>(null);
	let categoryFilter = $state('all');

	const CATEGORY_LABELS: Record<string, string> = {
		api_key: 'API Keys & Delivery Tokens',
		secret: 'Secrets & Connected Accounts',
		asset_license: 'Asset Licenses',
		system: 'System & Providers',
	};

	const availableCategories = $derived(
		Array.from(new Set(['api_key', 'secret', 'asset_license', ...alerts.map((a) => a.category)])),
	);

	function formatUtc(iso: string | null): string {
		if (!iso) return '—';
		const d = new Date(iso);
		if (Number.isNaN(d.getTime())) return iso;
		return d.toISOString().slice(0, 16).replace('T', ' ') + ' UTC';
	}

	const filteredAlerts = $derived(
		categoryFilter === 'all' ? alerts : alerts.filter((a) => a.category === categoryFilter),
	);

	function sevClass(sev: string): string {
		if (sev === 'critical') return 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300';
		if (sev === 'warning') return 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300';
		return 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300';
	}

	async function ensurePartitions() {
		ensuring = true;
		feedback = null;
		try {
			const res = await api.post('/admin/ops/partitions/ensure', {});
			feedback = { type: 'ok', text: `Ensured ${res.ensured ?? 0} quarterly partition combinations.` };
			onRefresh();
		} catch (e: any) {
			feedback = { type: 'err', text: e?.message ?? 'Failed to ensure partitions.' };
		} finally {
			ensuring = false;
		}
	}
</script>

<div class="space-y-6">
	{#if feedback}
		<div class={`p-3 rounded-md text-sm ${feedback.type === 'ok' ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-red-50 text-red-800 border border-red-200'}`}>
			{feedback.text}
		</div>
	{/if}

	<section class="p-5 rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 space-y-4">
		<div class="flex flex-wrap items-center justify-between gap-3">
			<div>
				<h2 class="text-base font-semibold">PostgreSQL Partition Coverage</h2>
				<p class="text-xs text-gray-500">
					{#if partitions?.supported}
						{partitions.presentCount} / {partitions.expectedCount} expected quarterly partitions present ({partitions.quarters.join(', ')}).
					{:else}
						Non-partitioned schema detected.
					{/if}
				</p>
			</div>
			<button
				type="button"
				class="px-3 py-1.5 text-sm font-medium rounded-md bg-blue-600 text-white hover:bg-blue-700 disabled:opacity-50"
				disabled={ensuring || !partitions?.supported}
				onclick={ensurePartitions}
			>
				{ensuring ? 'Ensuring…' : 'Ensure Upcoming Partitions'}
			</button>
		</div>

		{#if partitions?.supported && partitions.missing.length > 0}
			<table class="w-full text-sm">
				<thead class="bg-gray-50 dark:bg-gray-800 text-left text-xs uppercase text-gray-500">
					<tr>
						<th class="px-3 py-2">Severity</th>
						<th class="px-3 py-2">Table</th>
						<th class="px-3 py-2">Site</th>
						<th class="px-3 py-2">Quarter</th>
						<th class="px-3 py-2">Missing Partition</th>
					</tr>
				</thead>
				<tbody class="divide-y divide-gray-200 dark:divide-gray-700">
					{#each partitions.missing as m}
						<tr>
							<td class="px-3 py-2">
								<span class={`px-2 py-0.5 text-xs font-medium rounded-full ${sevClass(m.severity)}`}>{m.severity}</span>
							</td>
							<td class="px-3 py-2 font-mono text-xs">{m.table}</td>
							<td class="px-3 py-2">{m.siteDomain} (#{m.siteId})</td>
							<td class="px-3 py-2">{m.quarter}</td>
							<td class="px-3 py-2 font-mono text-xs">{m.partitionName}</td>
						</tr>
					{/each}
				</tbody>
			</table>
		{:else if partitions?.supported}
			<p class="text-sm text-emerald-700 dark:text-emerald-300">All current and upcoming quarterly partitions are present.</p>
		{/if}
	</section>

	<section class="p-5 rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 space-y-4">
		<div class="flex flex-wrap items-center justify-between gap-3">
			<div>
				<h2 class="text-base font-semibold">Expiring API Keys, Secrets &amp; Asset Licenses</h2>
				<p class="text-xs text-gray-500">{filteredAlerts.length} alert(s) matching filter.</p>
			</div>
			<select aria-label="Filter alerts by category" bind:value={categoryFilter} class="rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5 text-sm">
				<option value="all">All Categories</option>
				{#each availableCategories as cat}
					<option value={cat}>{CATEGORY_LABELS[cat] ?? cat}</option>
				{/each}
			</select>
		</div>

		<div class="overflow-x-auto">
			<table class="w-full text-sm">
				<thead class="bg-gray-50 dark:bg-gray-800 text-left text-xs uppercase text-gray-500">
					<tr>
						<th class="px-3 py-2">Severity</th>
						<th class="px-3 py-2">Category</th>
						<th class="px-3 py-2">Alert</th>
						<th class="px-3 py-2">Expires</th>
						<th class="px-3 py-2 text-right">Action</th>
					</tr>
				</thead>
				<tbody class="divide-y divide-gray-200 dark:divide-gray-700">
					{#each filteredAlerts as alert}
						<tr>
							<td class="px-3 py-2">
								<span class={`px-2 py-0.5 text-xs font-medium rounded-full ${sevClass(alert.severity)}`}>{alert.severity}</span>
							</td>
							<td class="px-3 py-2 text-xs">{alert.category}</td>
							<td class="px-3 py-2">
								<div class="font-medium">{alert.title}</div>
								<div class="text-xs text-gray-500">{alert.summary}</div>
							</td>
							<td class="px-3 py-2 text-xs font-mono">{formatUtc(alert.expiresAt)}</td>
							<td class="px-3 py-2 text-right">
								{#if alert.actionPath}
									<a href={`#${alert.actionPath}`} class="text-xs text-blue-600 underline">Open</a>
								{/if}
							</td>
						</tr>
					{:else}
						<tr>
							<td colspan="5" class="px-4 py-6 text-center text-gray-500">No expiring credentials, secrets, or licenses found.</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</div>
	</section>
</div>
