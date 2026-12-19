<script lang="ts">
	interface ApiClient {
		post: (path: string, body?: unknown) => Promise<any>;
	}

	let { api }: { api?: ApiClient } = $props();

	let code = $state('');
	let occurrenceId = $state<number | string | null>('');
	let statusMessage = $state('');
	let outcome = $state('');
	let submitting = $state(false);

	async function handleScan(event: SubmitEvent): Promise<void> {
		event.preventDefault();
		const trimmedCode = code.trim();
		if (!trimmedCode || !api) return;
		submitting = true;
		statusMessage = '';
		outcome = '';
		try {
			const payload: Record<string, unknown> = { token: trimmedCode, deviceLabel: 'admin-scanner' };
			const occText = String(occurrenceId ?? '').trim();
			if (occText) {
				payload.occurrenceId = Number(occText);
			}
			const data = await api.post('/admin/events/checkin/scan', payload);
			outcome = String(data?.outcome || 'success');
			statusMessage = data?.ticket
				? `${outcome.toUpperCase()}: ${data.ticket.ticketCode} (${data.ticket.holderName})`
				: `${outcome.toUpperCase()}: Ticket checked in.`;
			code = '';
		} catch (e: unknown) {
			const err = e as { body?: { outcome?: string; ticket?: { ticketCode?: string; holderName?: string }; error?: string }; message?: string };
			outcome = String(err?.body?.outcome || 'error');
			statusMessage = err?.body?.ticket
				? `${outcome.toUpperCase()}: ${err.body.ticket.ticketCode} (${err.body.ticket.holderName})`
				: String(err?.body?.error || err?.message || 'Check-in request failed.');
		} finally {
			submitting = false;
		}
	}
</script>

<div class="max-w-lg space-y-4 p-4">
	<div>
		<h1 class="text-xl font-semibold">Ticket Check-In Scanner</h1>
		<p class="text-sm text-text-muted">Scan a signed QR token or enter a human-readable ticket code (e.g. EVT-XXXX-XXXX).</p>
	</div>

	<form onsubmit={handleScan} class="space-y-3 rounded border border-border bg-surface p-4">
		<div>
			<label for="checkin-code" class="mb-1 block text-xs font-medium uppercase tracking-wide text-text-muted">
				Ticket Code or Signed Token
			</label>
			<input
				id="checkin-code"
				type="text"
				bind:value={code}
				placeholder="EVT-8F3K-29QW or v1...."
				class="w-full rounded border border-border px-3 py-2 text-sm"
				required
			/>
		</div>
		<div>
			<label for="checkin-occ" class="mb-1 block text-xs font-medium uppercase tracking-wide text-text-muted">
				Occurrence ID (optional)
			</label>
			<input
				id="checkin-occ"
				type="number"
				bind:value={occurrenceId}
				placeholder="Restrict check-in to occurrence"
				class="w-full rounded border border-border px-3 py-2 text-sm"
			/>
		</div>
		<button
			type="submit"
			disabled={submitting}
			class="rounded bg-accent px-4 py-2 text-sm font-medium text-white hover:opacity-90 disabled:opacity-50"
		>
			{submitting ? 'Validating…' : 'Check In Ticket'}
		</button>
	</form>

	{#if statusMessage}
		<div
			class="rounded border px-3 py-2 text-sm font-medium {outcome === 'success'
				? 'border-emerald-300 bg-emerald-50 text-emerald-800'
				: 'border-amber-300 bg-amber-50 text-amber-800'}"
		>
			{statusMessage}
		</div>
	{/if}
</div>
