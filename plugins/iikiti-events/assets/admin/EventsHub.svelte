<script lang="ts">
	import { onMount } from 'svelte';

	interface ApiClient {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: unknown) => Promise<any>;
		delete: (path: string) => Promise<any>;
	}

	let { api }: { api?: ApiClient } = $props();

	interface EventItem {
		id: number;
		slug: string;
		title: string;
		timezone: string;
		startAt: string | null;
		endAt: string | null;
		attendanceMode: string;
		status: string;
		venueName: string | null;
		isPublished: boolean;
	}

	let events = $state<EventItem[]>([]);
	let ecommerceActive = $state(false);
	let loading = $state(true);
	let error = $state('');

	async function loadEvents(): Promise<void> {
		if (!api) {
			error = 'Admin API client not available.';
			loading = false;
			return;
		}
		loading = true;
		error = '';
		try {
			const data = await api.get('/admin/events');
			events = Array.isArray(data?.items) ? data.items : [];
			ecommerceActive = Boolean(data?.ecommerceCheckoutActive);
		} catch (e) {
			error = e instanceof Error ? e.message : 'Unable to load events.';
		} finally {
			loading = false;
		}
	}

	async function syncOccurrences(eventId: number): Promise<void> {
		if (!api) return;
		try {
			await api.post(`/admin/events/${eventId}/sync-occurrences`, {});
			await loadEvents();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to sync occurrences.';
		}
	}

	onMount(() => {
		void loadEvents();
	});
</script>

<div class="space-y-4 p-4">
	<div class="flex flex-wrap items-center justify-between gap-3">
		<div>
			<h1 class="text-xl font-semibold">Events & Bookings</h1>
			<p class="text-sm text-text-muted">
				Manage events, recurring schedules, and ticket tiers.
				{#if ecommerceActive}
					<span class="ml-2 rounded bg-emerald-100 px-2 py-0.5 text-xs text-emerald-800">Paid Ticketing Active</span>
				{:else}
					<span class="ml-2 rounded bg-amber-100 px-2 py-0.5 text-xs text-amber-800">Standalone RSVP Mode</span>
				{/if}
			</p>
		</div>
		<a
			href="#/pipelines?group=Events%20%26%20Bookings"
			class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover"
		>
			Manage Events & Bookings Pipelines
		</a>
	</div>

	{#if error}
		<div class="rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">{error}</div>
	{/if}

	{#if loading}
		<p class="text-sm text-text-muted">Loading events…</p>
	{:else if events.length === 0}
		<div class="rounded border border-border bg-surface p-6 text-center text-sm text-text-muted">
			No events yet. Create an event via the API or Admin form to get started.
		</div>
	{:else}
		<div class="overflow-x-auto rounded border border-border bg-surface">
			<table class="min-w-full divide-y divide-border text-sm">
				<thead class="bg-surface-muted text-left text-xs uppercase tracking-wide text-text-muted">
					<tr>
						<th class="px-3 py-2">Title</th>
						<th class="px-3 py-2">Slug</th>
						<th class="px-3 py-2">Start</th>
						<th class="px-3 py-2">Mode</th>
						<th class="px-3 py-2">Status</th>
						<th class="px-3 py-2">Actions</th>
					</tr>
				</thead>
				<tbody class="divide-y divide-border">
					{#each events as ev (ev.id)}
						<tr>
							<td class="px-3 py-2 font-medium">{ev.title}</td>
							<td class="px-3 py-2 text-text-muted">{ev.slug}</td>
							<td class="px-3 py-2">{ev.startAt ? new Date(ev.startAt).toLocaleString() : '—'}</td>
							<td class="px-3 py-2">{ev.attendanceMode}</td>
							<td class="px-3 py-2">{ev.status}{ev.isPublished ? '' : ' (draft)'}</td>
							<td class="px-3 py-2">
								<button
									type="button"
									class="rounded border border-border px-2 py-1 text-xs hover:bg-surface-hover"
									onclick={() => void syncOccurrences(ev.id)}
								>
									Sync Dates
								</button>
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</div>
	{/if}
</div>
