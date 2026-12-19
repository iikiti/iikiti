<script lang="ts">
	import { onMount } from 'svelte';

	interface ApiClient {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: unknown) => Promise<any>;
		getToken?: () => string | null;
		getSiteHost?: () => string | null;
	}

	let { api }: { api?: ApiClient } = $props();

	interface BookingItem {
		id: number;
		bookingNumber: string;
		bookingKind: string;
		attendeeName: string;
		attendeeEmail: string;
		state: string;
		totalMinor: number;
		amountPaidMinor: number;
		balanceDueMinor: number;
		currencyCode: string;
		createdAt: string;
	}

	let bookings = $state<BookingItem[]>([]);
	let loading = $state(true);
	let error = $state('');

	async function loadBookings(): Promise<void> {
		if (!api) {
			error = 'Admin API client not available.';
			loading = false;
			return;
		}
		loading = true;
		error = '';
		try {
			const data = await api.get('/admin/events/bookings');
			bookings = Array.isArray(data?.items) ? data.items : [];
		} catch (e) {
			error = e instanceof Error ? e.message : 'Unable to load bookings.';
		} finally {
			loading = false;
		}
	}

	async function cancelBooking(bookingId: number): Promise<void> {
		if (!api) return;
		try {
			await api.post(`/admin/events/bookings/${bookingId}/cancel`, { reason: 'Cancelled via Admin UI' });
			await loadBookings();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to cancel booking.';
		}
	}

	async function settleBalance(bookingId: number): Promise<void> {
		if (!api) return;
		try {
			await api.post(`/admin/events/bookings/${bookingId}/settle-balance`, {});
			await loadBookings();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to settle balance.';
		}
	}

	let exporting = $state<string | null>(null);

	async function exportAttendees(format: 'csv' | 'xlsx' | 'json'): Promise<void> {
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
				body: JSON.stringify({ dataset: 'event_attendees', format, mode: 'all' }),
			});
			if (!res.ok) {
				let msg = `Attendee export failed (HTTP ${res.status}).`;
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
				a.download = `event-attendees-export.${format}`;
				document.body.appendChild(a);
				a.click();
				a.remove();
			} finally {
				URL.revokeObjectURL(url);
			}
		} catch (e) {
			error = e instanceof Error ? e.message : 'Attendee export failed.';
		} finally {
			exporting = null;
		}
	}

	async function exportCsv(): Promise<void> {
		try {
			const headers: Record<string, string> = {};
			const token = api?.getToken?.();
			if (token) headers['X-AUTH-TOKEN'] = token;
			const siteHost = api?.getSiteHost?.();
			if (siteHost) headers['X-SITE-HOST'] = siteHost;
			const res = await fetch('/api/admin/events/bookings/export.csv', {
				credentials: 'same-origin',
				headers,
			});
			if (!res.ok) throw new Error('CSV export failed.');
			const blob = await res.blob();
			const url = URL.createObjectURL(blob);
			const a = document.createElement('a');
			a.href = url;
			a.download = 'events-bookings.csv';
			a.click();
			URL.revokeObjectURL(url);
		} catch (e) {
			error = e instanceof Error ? e.message : 'CSV export failed.';
		}
	}

	onMount(() => {
		void loadBookings();
	});
</script>

<div class="space-y-4 p-4">
	<div class="flex flex-wrap items-center justify-between gap-3">
		<div>
			<h1 class="text-xl font-semibold">Bookings & Attendee Roster</h1>
			<p class="text-sm text-text-muted">Track confirmations, deposits, cancellations, and export rosters.</p>
		</div>
		<div class="flex flex-wrap items-center gap-2">
			<button
				type="button"
				disabled={Boolean(exporting)}
				onclick={() => void exportAttendees('csv')}
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
			>
				{exporting === 'csv' ? 'Exporting…' : 'Attendees CSV'}
			</button>
			<button
				type="button"
				disabled={Boolean(exporting)}
				onclick={() => void exportAttendees('xlsx')}
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
			>
				{exporting === 'xlsx' ? 'Exporting…' : 'Attendees Excel'}
			</button>
			<button
				type="button"
				disabled={Boolean(exporting)}
				onclick={() => void exportAttendees('json')}
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
			>
				{exporting === 'json' ? 'Exporting…' : 'Attendees JSON'}
			</button>
			<button
				type="button"
				onclick={() => void exportCsv()}
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover"
			>
				Bookings CSV
			</button>
			<a
				href="#/data-export?dataset=event_attendees"
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover"
			>
				Filter &amp; Export…
			</a>
			<a
				href="#/pipelines?group=Events%20%26%20Bookings"
				class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover"
			>
				Booking Pipelines
			</a>
		</div>
	</div>

	{#if error}
		<div class="rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{error}</div>
	{/if}

	{#if loading}
		<p class="text-sm text-text-muted">Loading bookings…</p>
	{:else if bookings.length === 0}
		<div class="rounded border border-border bg-surface p-6 text-center text-sm text-text-muted">
			No bookings recorded yet.
		</div>
	{:else}
		<div class="overflow-x-auto rounded border border-border bg-surface">
			<table class="min-w-full divide-y divide-border text-sm">
				<thead class="bg-surface-muted text-left text-xs uppercase tracking-wide text-text-muted">
					<tr>
						<th class="px-3 py-2">Booking #</th>
						<th class="px-3 py-2">Attendee</th>
						<th class="px-3 py-2">Email</th>
						<th class="px-3 py-2">State</th>
						<th class="px-3 py-2">Paid / Total</th>
						<th class="px-3 py-2">Actions</th>
					</tr>
				</thead>
				<tbody class="divide-y divide-border">
					{#each bookings as b (b.id)}
						<tr>
							<td class="px-3 py-2 font-mono text-xs">{b.bookingNumber}</td>
							<td class="px-3 py-2 font-medium">{b.attendeeName}</td>
							<td class="px-3 py-2 text-text-muted">{b.attendeeEmail}</td>
							<td class="px-3 py-2">{b.state}</td>
							<td class="px-3 py-2">
								{b.currencyCode} {(b.amountPaidMinor / 100).toFixed(2)} / {(b.totalMinor / 100).toFixed(2)}
							</td>
							<td class="flex gap-1 px-3 py-2">
								{#if b.state === 'deposit_paid'}
									<button
										type="button"
										class="rounded border border-border px-2 py-1 text-xs hover:bg-surface-hover"
										onclick={() => void settleBalance(b.id)}
									>
										Settle Balance
									</button>
								{/if}
								{#if b.state !== 'cancelled' && b.state !== 'refunded' && b.state !== 'expired'}
									<button
										type="button"
										class="rounded border border-red-300 px-2 py-1 text-xs text-red-700 hover:bg-red-50"
										onclick={() => void cancelBooking(b.id)}
									>
										Cancel
									</button>
								{/if}
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</div>
	{/if}
</div>
