<script lang="ts">
	import { onMount } from 'svelte';

	interface ApiClient {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: unknown) => Promise<any>;
		delete: (path: string) => Promise<any>;
		getToken?: () => string | null;
		getSiteHost?: () => string | null;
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

	let exporting = $state<string | null>(null);

	async function quickExport(format: 'csv' | 'xlsx' | 'json'): Promise<void> {
		exporting = format;
		error = '';
		try {
			const headers: Record<string, string> = { 'Content-Type': 'application/json' };
			const token = api?.getToken?.();
			if (token) headers['X-AUTH-TOKEN'] = token;
			const siteHost = api?.getSiteHost?.();
			if (siteHost) headers['X-SITE-HOST'] = siteHost;
			const res = await fetch('/api/admin/exports/download', {
				method: 'POST',
				credentials: 'same-origin',
				headers,
				body: JSON.stringify({ dataset: 'events', format, mode: 'all' }),
			});
			if (!res.ok) {
				let msg = `Export failed (HTTP ${res.status}).`;
				try {
					const data = await res.json();
					if (typeof data?.error === 'string' && data.error) msg = data.error;
				} catch {
					// keep default message
				}
				throw new Error(msg);
			}
			const blob = await res.blob();
			const url = URL.createObjectURL(blob);
			try {
				const a = document.createElement('a');
				a.href = url;
				a.download = `events-export.${format}`;
				document.body.appendChild(a);
				a.click();
				a.remove();
			} finally {
				URL.revokeObjectURL(url);
			}
		} catch (e) {
			error = e instanceof Error ? e.message : 'Export failed.';
		} finally {
			exporting = null;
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
		<div class="flex flex-wrap items-center gap-2">
			<button
				type="button"
				disabled={Boolean(exporting)}
				onclick={() => void quickExport('csv')}
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
			>
				{exporting === 'csv' ? 'Exporting…' : 'Export CSV'}
			</button>
			<button
				type="button"
				disabled={Boolean(exporting)}
				onclick={() => void quickExport('xlsx')}
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
			>
				{exporting === 'xlsx' ? 'Exporting…' : 'Export Excel'}
			</button>
			<button
				type="button"
				disabled={Boolean(exporting)}
				onclick={() => void quickExport('json')}
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
			>
				{exporting === 'json' ? 'Exporting…' : 'Export JSON'}
			</button>
			<a
				href="#/data-export?dataset=events"
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover"
			>
				Filter &amp; Export…
			</a>
			<a
				href="#/pipelines?group=Events%20%26%20Bookings"
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover"
			>
				Manage Events & Bookings Pipelines
			</a>
		</div>
	</div>

	{#if error}
		<div class="rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{error}</div>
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
