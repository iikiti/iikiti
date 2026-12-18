<script lang="ts">
	import SourceStep from './SourceStep.svelte';
	import MappingStep from './MappingStep.svelte';
	import PreviewStep from './PreviewStep.svelte';
	import ExecutionStep from './ExecutionStep.svelte';

	let { siteId = 1 }: { siteId?: number } = $props();

	let tab = $state<'wizard' | 'history'>('wizard');
	let step = $state<'source' | 'mapping' | 'preview' | 'execution'>('source');
	let error = $state<string | null>(null);
	let busy = $state(false);

	let drivers = $state<any[]>([]);
	let contentTypes = $state<any[]>([]);
	let redirectsPluginActive = $state(false);
	let history = $state<any[]>([]);

	let currentRun = $state<Record<string, any> | null>(null);
	let inspection = $state<Record<string, any> | null>(null);
	let previewData = $state<Record<string, any> | null>(null);
	let batchStatus = $state<Record<string, any> | null>(null);
	let pollTimer: ReturnType<typeof setInterval> | null = null;

	async function readJsonSafe(res: Response): Promise<Record<string, any>> {
		try {
			return await res.json();
		} catch {
			return { error: `Request failed with HTTP ${res.status}.` };
		}
	}

	async function loadCatalog() {
		const res = await fetch(`/api/admin/importers/drivers?siteId=${siteId}`);
		if (!res.ok) return;
		const data = await readJsonSafe(res);
		drivers = data.drivers ?? [];
		contentTypes = data.contentTypes ?? [];
		redirectsPluginActive = Boolean(data.redirectsPluginActive);
	}

	async function loadHistory() {
		const res = await fetch(`/api/admin/importers/runs?siteId=${siteId}`);
		if (!res.ok) return;
		const data = await readJsonSafe(res);
		history = data.items ?? [];
	}

	let lastSiteId = $state<number | null>(null);
	$effect(() => {
		const activeSite = siteId;
		if (lastSiteId !== null && lastSiteId !== activeSite) {
			resetWizard();
		}
		lastSiteId = activeSite;
		loadCatalog();
		loadHistory();
		return () => {
			if (pollTimer) clearInterval(pollTimer);
		};
	});

	async function handleStage(payload: {
		driver: string;
		inputMode: 'upload' | 'remote_url';
		file?: File | null;
		remoteBaseUrl?: string;
		remoteEndpoint?: string;
		authBearer?: string;
		options: Record<string, unknown>;
	}) {
		error = null;
		busy = true;
		try {
			let res: Response;
			if (payload.inputMode === 'upload') {
				const form = new FormData();
				form.set('siteId', String(siteId));
				form.set('driver', payload.driver);
				form.set('options', JSON.stringify(payload.options));
				if (payload.file) form.set('file', payload.file);
				res = await fetch('/api/admin/importers/runs', { method: 'POST', body: form });
			} else {
				res = await fetch('/api/admin/importers/runs', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({
						siteId,
						driver: payload.driver,
						inputMode: 'remote_url',
						remoteBaseUrl: payload.remoteBaseUrl,
						remoteEndpoint: payload.remoteEndpoint,
						authBearer: payload.authBearer,
						options: payload.options,
					}),
				});
			}
			const data = await readJsonSafe(res);
			if (!res.ok) {
				error = data.error ?? 'Failed to stage import source.';
				return;
			}
			currentRun = data.run;
			inspection = data.inspection;
			step = 'mapping';
		} finally {
			busy = false;
		}
	}

	async function handlePreview(mapping: Record<string, unknown>, options: Record<string, unknown>) {
		if (!currentRun) return;
		error = null;
		busy = true;
		try {
			const res = await fetch(`/api/admin/importers/runs/${currentRun.id}/preview`, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ mapping, options }),
			});
			const data = await readJsonSafe(res);
			if (!res.ok) {
				error = data.error ?? 'Dry-run preview failed.';
				return;
			}
			currentRun = data.run;
			previewData = data.preview;
			step = 'preview';
		} finally {
			busy = false;
		}
	}

	async function handleExecute() {
		if (!currentRun) return;
		error = null;
		busy = true;
		try {
			const res = await fetch(`/api/admin/importers/runs/${currentRun.id}/execute`, { method: 'POST' });
			const data = await readJsonSafe(res);
			if (!res.ok) {
				error = data.error ?? 'Failed to start import.';
				return;
			}
			currentRun = { ...currentRun, status: data.status, batchJobId: data.batchJobId };
			step = 'execution';
			startPolling(currentRun.id);
		} finally {
			busy = false;
		}
	}

	function startPolling(runId: number) {
		if (pollTimer) clearInterval(pollTimer);
		pollTimer = setInterval(async () => {
			const res = await fetch(`/api/admin/importers/runs/${runId}`);
			if (!res.ok) return;
			const data = await readJsonSafe(res);
			currentRun = data.run;
			batchStatus = data.batch;
			if (['completed', 'completed_with_errors', 'failed', 'cancelled'].includes(data.run?.status ?? '')) {
				if (pollTimer) clearInterval(pollTimer);
				pollTimer = null;
				loadHistory();
			}
		}, 1500);
	}

	async function handleCancel() {
		if (!currentRun) return;
		await fetch(`/api/admin/importers/runs/${currentRun.id}/cancel`, { method: 'POST' });
		if (pollTimer) clearInterval(pollTimer);
		currentRun = { ...currentRun, status: 'cancelled' };
		loadHistory();
	}

	function resetWizard() {
		if (pollTimer) clearInterval(pollTimer);
		currentRun = null;
		inspection = null;
		previewData = null;
		batchStatus = null;
		error = null;
		step = 'source';
	}
</script>

<div class="imp-shell">
	<header class="imp-header">
		<h1>CMS Migration Importers</h1>
		<nav class="imp-tabs">
			<button type="button" class:active={tab === 'wizard'} onclick={() => (tab = 'wizard')}>New Import Wizard</button>
			<button type="button" class:active={tab === 'history'} onclick={() => { tab = 'history'; loadHistory(); }}>Import History</button>
		</nav>
	</header>

	{#if error}
		<div class="imp-error">{error}</div>
	{/if}

	{#if tab === 'wizard'}
		{#if step === 'source'}
			<SourceStep {drivers} {redirectsPluginActive} submitting={busy} onStage={handleStage} />
		{:else if step === 'mapping' && inspection}
			<MappingStep
				sourceTypes={inspection.sourceTypes ?? []}
				taxonomies={inspection.taxonomies ?? []}
				mediaCount={inspection.mediaCount ?? 0}
				warnings={inspection.warnings ?? []}
				{contentTypes}
				submitting={busy}
				onBack={() => (step = 'source')}
				onPreview={handlePreview}
			/>
		{:else if step === 'preview' && previewData}
			<PreviewStep
				preview={previewData}
				submitting={busy}
				onBack={() => (step = 'mapping')}
				onExecute={handleExecute}
			/>
		{:else if step === 'execution' && currentRun}
			<ExecutionStep
				run={currentRun}
				batch={batchStatus}
				onCancel={handleCancel}
				onNewImport={resetWizard}
			/>
		{/if}
	{:else}
		<div class="imp-history">
			{#if history.length === 0}
				<p>No migration import runs recorded yet for this site.</p>
			{:else}
				<table class="imp-table">
					<thead>
						<tr><th>ID</th><th>Driver</th><th>Source</th><th>Status</th><th>Created</th></tr>
					</thead>
					<tbody>
						{#each history as item (item.id)}
							<tr>
								<td>#{item.id}</td>
								<td>{item.driver}</td>
								<td>{item.sourceLabel}</td>
								<td><strong>{item.status}</strong></td>
								<td>{item.createdAt}</td>
							</tr>
						{/each}
					</tbody>
				</table>
			{/if}
		</div>
	{/if}
</div>

<style>
	.imp-shell { display: grid; gap: 1.25rem; max-width: 1100px; }
	.imp-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; }
	.imp-header h1 { margin: 0; font-size: 1.5rem; }
	.imp-tabs { display: flex; gap: 0.5rem; }
	.imp-tabs button {
		padding: 0.45rem 0.9rem; border: 1px solid #d1d5db; border-radius: 6px;
		background: #fff; cursor: pointer;
	}
	.imp-tabs button.active { background: #111827; color: #fff; border-color: #111827; }
	.imp-error { padding: 0.75rem 1rem; border-radius: 6px; background: #fee2e2; color: #991b1b; }
	.imp-table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
	.imp-table th, .imp-table td { text-align: left; padding: 0.5rem; border-bottom: 1px solid #e5e7eb; }
</style>
