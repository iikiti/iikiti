<script lang="ts">
	import { onMount } from 'svelte';

	interface ApiClient {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: unknown) => Promise<any>;
	}

	let { api }: { api?: ApiClient } = $props();

	interface ResourceItem {
		id: number;
		slug: string;
		name: string;
		kind: string;
		timezone: string;
		slotDurationMin: number;
		capacity: number;
		priceMinor: number;
		currencyCode: string;
		enabled: boolean;
	}

	let resources = $state<ResourceItem[]>([]);
	let loading = $state(true);
	let error = $state('');

	async function loadResources(): Promise<void> {
		if (!api) {
			error = 'Admin API client not available.';
			loading = false;
			return;
		}
		loading = true;
		error = '';
		try {
			const data = await api.get('/admin/events/resources');
			resources = Array.isArray(data?.items) ? data.items : [];
		} catch (e) {
			error = e instanceof Error ? e.message : 'Unable to load resources.';
		} finally {
			loading = false;
		}
	}

	async function syncResource(resourceId: number): Promise<void> {
		if (!api) return;
		try {
			await api.post(`/admin/events/resources/${resourceId}/sync-ecommerce`, {});
			await loadResources();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to sync resource to e-commerce.';
		}
	}

	onMount(() => {
		void loadResources();
	});
</script>

<div class="space-y-4 p-4">
	<div class="flex flex-wrap items-center justify-between gap-3">
		<div>
			<h1 class="text-xl font-semibold">Bookable Resources</h1>
			<p class="text-sm text-text-muted">Manage appointments, rooms, equipment, and weekly availability windows.</p>
		</div>
		<a
			href="#/pipelines?group=Events%20%26%20Bookings"
			class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover"
		>
			Automate Resource Bookings
		</a>
	</div>

	{#if error}
		<div class="rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">{error}</div>
	{/if}

	{#if loading}
		<p class="text-sm text-text-muted">Loading resources…</p>
	{:else if resources.length === 0}
		<div class="rounded border border-border bg-surface p-6 text-center text-sm text-text-muted">
			No bookable resources configured yet.
		</div>
	{:else}
		<div class="overflow-x-auto rounded border border-border bg-surface">
			<table class="min-w-full divide-y divide-border text-sm">
				<thead class="bg-surface-muted text-left text-xs uppercase tracking-wide text-text-muted">
					<tr>
						<th class="px-3 py-2">Name</th>
						<th class="px-3 py-2">Kind</th>
						<th class="px-3 py-2">Slot (min)</th>
						<th class="px-3 py-2">Capacity</th>
						<th class="px-3 py-2">Timezone</th>
						<th class="px-3 py-2">Status</th>
						<th class="px-3 py-2">Actions</th>
					</tr>
				</thead>
				<tbody class="divide-y divide-border">
					{#each resources as r (r.id)}
						<tr>
							<td class="px-3 py-2 font-medium">{r.name}</td>
							<td class="px-3 py-2">{r.kind}</td>
							<td class="px-3 py-2">{r.slotDurationMin}</td>
							<td class="px-3 py-2">{r.capacity}</td>
							<td class="px-3 py-2 text-text-muted">{r.timezone}</td>
							<td class="px-3 py-2">{r.enabled ? 'Enabled' : 'Disabled'}</td>
							<td class="px-3 py-2">
								{#if r.priceMinor > 0}
									<button
										type="button"
										class="rounded border border-border px-2 py-1 text-xs hover:bg-surface-hover"
										onclick={() => void syncResource(r.id)}
									>
										Sync Catalog
									</button>
								{:else}
									<span class="text-xs text-text-muted">Free</span>
								{/if}
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</div>
	{/if}
</div>
