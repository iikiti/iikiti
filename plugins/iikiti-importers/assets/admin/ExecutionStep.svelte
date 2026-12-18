<script lang="ts">
	let {
		run,
		batch = null,
		onCancel,
		onNewImport,
	}: {
		run: Record<string, any>;
		batch: Record<string, any> | null;
		onCancel: () => void;
		onNewImport: () => void;
	} = $props();

	const total = $derived(batch?.totalItems ?? run?.resultReport?.total ?? 0);
	const succeeded = $derived(batch?.succeededItems ?? run?.resultReport?.succeeded ?? 0);
	const failed = $derived(batch?.failedItems ?? run?.resultReport?.failed ?? 0);
	const skipped = $derived(batch?.skippedItems ?? run?.resultReport?.skipped ?? 0);
	const done = $derived(succeeded + failed + skipped);
	const percent = $derived(total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 100);
	const isTerminal = $derived(['completed', 'completed_with_errors', 'failed', 'cancelled'].includes(run?.status ?? ''));
</script>

<div class="imp-panel">
	<h2 class="imp-heading">4. Import Execution &amp; Status</h2>

	<div class="imp-meta">
		Run <strong>#{run?.id}</strong> ({run?.driver}) — Status: <strong class="imp-status">{run?.status}</strong>
	</div>

	<div class="imp-progress">
		<div class="imp-progress-bar" style="width: {percent}%"></div>
	</div>
	<p>{done} / {total} processed ({percent}%)</p>

	<div class="imp-cards">
		<div class="imp-card"><strong>{succeeded}</strong><span>Succeeded</span></div>
		<div class="imp-card"><strong>{failed}</strong><span>Failed</span></div>
		<div class="imp-card"><strong>{skipped}</strong><span>Skipped</span></div>
	</div>

	<div class="imp-actions">
		{#if !isTerminal}
			<button type="button" class="imp-btn-danger" onclick={onCancel}>Cancel Import</button>
		{:else}
			<button type="button" class="imp-btn-primary" onclick={onNewImport}>Start Another Import</button>
		{/if}
	</div>
</div>

<style>
	.imp-panel { display: grid; gap: 1rem; }
	.imp-heading { margin: 0; font-size: 1.15rem; }
	.imp-meta { font-size: 0.95rem; }
	.imp-status { text-transform: uppercase; }
	.imp-progress { width: 100%; height: 12px; background: #e5e7eb; border-radius: 999px; overflow: hidden; }
	.imp-progress-bar { height: 100%; background: #2563eb; transition: width 0.25s ease; }
	.imp-cards { display: grid; grid-template-columns: repeat(3, minmax(120px, 1fr)); gap: 0.75rem; }
	.imp-card { display: grid; padding: 0.85rem; border: 1px solid #e5e7eb; border-radius: 8px; background: #f9fafb; }
	.imp-card strong { font-size: 1.35rem; }
	.imp-card span { font-size: 0.85rem; color: #6b7280; }
	.imp-actions { display: flex; gap: 0.75rem; }
	.imp-btn-primary { padding: 0.55rem 1rem; border: none; border-radius: 6px; background: #2563eb; color: #fff; font-weight: 600; cursor: pointer; }
	.imp-btn-danger { padding: 0.55rem 1rem; border: none; border-radius: 6px; background: #dc2626; color: #fff; font-weight: 600; cursor: pointer; }
</style>
