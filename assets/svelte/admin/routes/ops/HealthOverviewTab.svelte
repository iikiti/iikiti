<script lang="ts">
	interface CheckItem {
		status: string;
		latencyMs: number;
	}

	interface Props {
		health: {
			generatedAt?: string;
			readiness?: {
				healthy: boolean;
				status: string;
				checks: Record<string, CheckItem>;
			};
			maintenance?: {
				globalMode: string;
			};
			dlq?: {
				count: number;
			};
			partitions?: {
				supported: boolean;
				status: string;
				presentCount: number;
				expectedCount: number;
				missingCount: number;
			};
			alertCounts?: {
				critical: number;
				warning: number;
				info: number;
			};
		} | null;
		loading: boolean;
		onRefresh: () => void;
	}

	let { health, loading, onRefresh }: Props = $props();

	function badgeClass(status: string): string {
		if (status === 'ok' || status === 'normal') return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300';
		if (status === 'warning' || status === 'read_only') return 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300';
		return 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300';
	}
</script>

<div class="space-y-6">
	<div class="flex items-center justify-between">
		<div>
			<h2 class="text-lg font-semibold">System Health &amp; Probes</h2>
			<p class="text-sm text-gray-500 dark:text-gray-400">
				Kubernetes / load-balancer endpoints:
				<code class="px-1.5 py-0.5 rounded bg-gray-100 dark:bg-gray-800">/healthz</code> (liveness) and
				<code class="px-1.5 py-0.5 rounded bg-gray-100 dark:bg-gray-800">/readyz</code> (readiness).
			</p>
		</div>
		<button
			type="button"
			class="px-3 py-1.5 text-sm font-medium rounded-md border border-gray-300 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-800 disabled:opacity-50"
			disabled={loading}
			onclick={onRefresh}
		>
			{loading ? 'Refreshing…' : 'Refresh'}
		</button>
	</div>

	{#if health}
		<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
			<div class="p-4 rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900">
				<div class="text-xs uppercase tracking-wide text-gray-500">Readiness</div>
				<div class="mt-2 flex items-center justify-between">
					<span class="text-lg font-semibold capitalize">{health.readiness?.status ?? 'unknown'}</span>
					<span class={`px-2 py-0.5 text-xs font-medium rounded-full ${badgeClass(health.readiness?.status ?? 'unavailable')}`}>
						{health.readiness?.healthy ? 'Healthy' : 'Degraded'}
					</span>
				</div>
			</div>

			<div class="p-4 rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900">
				<div class="text-xs uppercase tracking-wide text-gray-500">Global Mode</div>
				<div class="mt-2 flex items-center justify-between">
					<span class="text-lg font-semibold">{health.maintenance?.globalMode ?? 'normal'}</span>
					<span class={`px-2 py-0.5 text-xs font-medium rounded-full ${badgeClass(health.maintenance?.globalMode ?? 'normal')}`}>
						{health.maintenance?.globalMode === 'normal' ? 'Live' : 'Active'}
					</span>
				</div>
			</div>

			<div class="p-4 rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900">
				<div class="text-xs uppercase tracking-wide text-gray-500">Failed Queue (DLQ)</div>
				<div class="mt-2 flex items-center justify-between">
					<span class="text-lg font-semibold">{health.dlq?.count ?? 0}</span>
					<span class={`px-2 py-0.5 text-xs font-medium rounded-full ${(health.dlq?.count ?? 0) === 0 ? badgeClass('ok') : badgeClass('warning')}`}>
						{(health.dlq?.count ?? 0) === 0 ? 'Clear' : 'Needs Review'}
					</span>
				</div>
			</div>

			<div class="p-4 rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900">
				<div class="text-xs uppercase tracking-wide text-gray-500">Alerts</div>
				<div class="mt-2 flex items-center gap-2 text-sm">
					<span class="px-2 py-0.5 rounded-full bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300">
						{health.alertCounts?.critical ?? 0} critical
					</span>
					<span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300">
						{health.alertCounts?.warning ?? 0} warn
					</span>
					{#if (health.alertCounts?.info ?? 0) > 0}
						<span class="px-2 py-0.5 rounded-full bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300">
							{health.alertCounts?.info} info
						</span>
					{/if}
				</div>
			</div>
		</div>

		<div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 overflow-hidden">
			<div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700 font-medium text-sm">
				Subsystem Readiness Checks
			</div>
			<table class="w-full text-sm">
				<thead class="bg-gray-50 dark:bg-gray-800 text-left text-xs uppercase text-gray-500">
					<tr>
						<th class="px-4 py-2">Subsystem</th>
						<th class="px-4 py-2">Status</th>
						<th class="px-4 py-2">Latency</th>
					</tr>
				</thead>
				<tbody class="divide-y divide-gray-200 dark:divide-gray-700">
					{#each Object.entries(health.readiness?.checks ?? {}) as [name, check]}
						<tr>
							<td class="px-4 py-2.5 font-medium capitalize">{name}</td>
							<td class="px-4 py-2.5">
								<span class={`px-2 py-0.5 text-xs font-medium rounded-full ${badgeClass(check.status)}`}>
									{check.status}
								</span>
							</td>
							<td class="px-4 py-2.5 text-gray-500">{check.latencyMs} ms</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</div>
	{:else if loading}
		<p class="text-sm text-gray-500">Loading subsystem health…</p>
	{:else}
		<p class="text-sm text-gray-500">No health data available.</p>
	{/if}
</div>
