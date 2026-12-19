<script lang="ts">
	import ConditionGroupEditor from './ConditionGroupEditor.svelte';
	import {
		createEmptyGroup,
		downloadExport,
		fetchExportDatasets,
		previewExport,
		type ConditionGroupNode,
		type ExportApiLike,
		type ExportDatasetMeta,
		type ExportFormat,
		type ExportMode,
		type ExportPreviewResponse,
	} from '../../lib/exportClient';

	interface Props {
		open: boolean;
		datasetKey: string;
		selectedIds?: number[];
		api?: ExportApiLike;
		onClose: () => void;
	}

	let { open, datasetKey, selectedIds = [], api, onClose }: Props = $props();

	let dataset = $state<ExportDatasetMeta | null>(null);
	let mode = $state<ExportMode>('all');
	let conditions = $state<ConditionGroupNode>(createEmptyGroup('and'));
	let selectedColumns = $state<string[]>([]);
	let preview = $state<ExportPreviewResponse | null>(null);
	let previewDirty = $state(false);
	let loadingMeta = $state(false);
	let loadingPreview = $state(false);
	let downloading = $state<ExportFormat | null>(null);
	let error = $state('');
	let loadSeq = 0;
	let previewSeq = 0;

	const titleId = `export-modal-title-${Math.random().toString(36).slice(2, 8)}`;

	function handleKeydown(event: KeyboardEvent): void {
		if (open && event.key === 'Escape') {
			event.preventDefault();
			onClose();
		}
	}

	async function loadDatasetMeta(): Promise<void> {
		const seq = ++loadSeq;
		loadingMeta = true;
		error = '';
		preview = null;
		previewDirty = false;
		try {
			const all = await fetchExportDatasets(api);
			if (seq !== loadSeq) return;
			const found = all.find((d) => d.key === datasetKey) ?? null;
			dataset = found;
			if (!found) {
				error = `Export dataset "${datasetKey}" is not available.`;
				return;
			}
			selectedColumns = found.fields.filter((f) => f.defaultSelected).map((f) => f.key);
			mode = selectedIds.length > 0 && found.supportsSelection ? 'selected' : 'all';
			conditions = createEmptyGroup('and');
			await runPreview();
		} catch (e) {
			if (seq !== loadSeq) return;
			error = e instanceof Error ? e.message : 'Unable to load export metadata.';
		} finally {
			if (seq === loadSeq) loadingMeta = false;
		}
	}

	async function runPreview(): Promise<void> {
		if (!dataset) return;
		const seq = ++previewSeq;
		loadingPreview = true;
		error = '';
		try {
			const res = await previewExport(
				{
					dataset: dataset.key,
					mode,
					selectedIds: mode === 'selected' ? selectedIds : undefined,
					conditions: mode === 'filtered' ? conditions : undefined,
					columns: selectedColumns,
				},
				api,
			);
			if (seq !== previewSeq) return;
			preview = res;
			previewDirty = false;
		} catch (e) {
			if (seq !== previewSeq) return;
			error = e instanceof Error ? e.message : 'Preview failed.';
			preview = null;
		} finally {
			if (seq === previewSeq) loadingPreview = false;
		}
	}

	async function handleDownload(format: ExportFormat): Promise<void> {
		if (!dataset || downloading) return;
		downloading = format;
		error = '';
		try {
			await downloadExport(
				{
					dataset: dataset.key,
					format,
					mode,
					selectedIds: mode === 'selected' ? selectedIds : undefined,
					conditions: mode === 'filtered' ? conditions : undefined,
					columns: selectedColumns,
				},
				api,
			);
		} catch (e) {
			error = e instanceof Error ? e.message : 'Export failed.';
		} finally {
			downloading = null;
		}
	}

	function toggleColumn(key: string): void {
		if (selectedColumns.includes(key)) {
			if (selectedColumns.length <= 1) return;
			selectedColumns = selectedColumns.filter((k) => k !== key);
		} else {
			selectedColumns = [...selectedColumns, key];
		}
		previewDirty = true;
	}

	function selectAllColumns(): void {
		if (!dataset) return;
		selectedColumns = dataset.fields.map((f) => f.key);
		previewDirty = true;
	}

	function selectDefaultColumns(): void {
		if (!dataset) return;
		selectedColumns = dataset.fields.filter((f) => f.defaultSelected).map((f) => f.key);
		previewDirty = true;
	}

	$effect(() => {
		if (open && datasetKey) {
			void loadDatasetMeta();
		}
	});
</script>

<svelte:window onkeydown={handleKeydown} />

{#if open}
	<div
		class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
		role="dialog"
		aria-modal="true"
		aria-labelledby={titleId}
		onclick={(e) => {
			if (e.target === e.currentTarget) onClose();
		}}
	>
		<div class="flex max-h-[90vh] w-full max-w-4xl flex-col overflow-hidden rounded-lg border border-border bg-surface shadow-xl">
			<div class="flex items-center justify-between border-b border-border px-5 py-3">
				<div>
					<h2 id={titleId} class="text-lg font-semibold">Export {dataset?.label ?? datasetKey}</h2>
					{#if dataset?.description}
						<p class="text-xs text-text-muted">{dataset.description}</p>
					{/if}
				</div>
				<button
					type="button"
					class="rounded border border-border px-2.5 py-1 text-sm hover:bg-surface-hover"
					onclick={onClose}
					aria-label="Close export dialog"
				>
					Close
				</button>
			</div>

			<div class="flex-1 space-y-4 overflow-y-auto p-5">
				{#if error}
					<div class="rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{error}</div>
				{/if}

				{#if loadingMeta}
					<p class="text-sm text-text-muted">Loading export options…</p>
				{:else if dataset}
					<fieldset class="space-y-2">
						<legend class="text-xs font-semibold uppercase tracking-wide text-text-muted">Scope</legend>
						<div class="flex flex-wrap gap-3 text-sm">
							{#if dataset.supportsSelection}
								<label class="flex items-center gap-1.5 {selectedIds.length === 0 ? 'opacity-50' : 'cursor-pointer'}">
									<input type="radio" name="export-mode" value="selected" bind:group={mode} onchange={() => (previewDirty = true)} disabled={selectedIds.length === 0} />
									Selected ({selectedIds.length})
								</label>
							{/if}
							<label class="flex cursor-pointer items-center gap-1.5">
								<input type="radio" name="export-mode" value="all" bind:group={mode} onchange={() => (previewDirty = true)} />
								All entries
							</label>
							<label class="flex cursor-pointer items-center gap-1.5">
								<input type="radio" name="export-mode" value="filtered" bind:group={mode} onchange={() => (previewDirty = true)} />
								Filtered (Visual Conditions)
							</label>
						</div>
					</fieldset>

					{#if mode === 'filtered'}
						<div class="space-y-2">
							<div class="text-xs font-semibold uppercase tracking-wide text-text-muted">Conditions</div>
							<ConditionGroupEditor
								group={conditions}
								fields={dataset.fields}
								onchange={(next) => {
									conditions = next;
									previewDirty = true;
								}}
							/>
						</div>
					{/if}

					<div class="space-y-2">
						<div class="flex items-center justify-between">
							<span class="text-xs font-semibold uppercase tracking-wide text-text-muted">Columns ({selectedColumns.length}/{dataset.fields.length})</span>
							<div class="flex gap-2 text-xs">
								<button type="button" class="underline" onclick={selectAllColumns}>Select All</button>
								<button type="button" class="underline" onclick={selectDefaultColumns}>Defaults</button>
							</div>
						</div>
						<div class="grid grid-cols-2 gap-1.5 rounded border border-border bg-surface-muted p-3 sm:grid-cols-3">
							{#each dataset.fields as field (field.key)}
								<label class="flex cursor-pointer items-center gap-1.5 text-xs">
									<input
										type="checkbox"
										checked={selectedColumns.includes(field.key)}
										onchange={() => toggleColumn(field.key)}
									/>
									<span>{field.label}</span>
								</label>
							{/each}
						</div>
					</div>

					<div class="space-y-2">
						<div class="flex items-center justify-between">
							<div class="text-xs font-semibold uppercase tracking-wide text-text-muted">
								Preview
								{#if preview}
									— {preview.totalMatching.toLocaleString()} matching row{preview.totalMatching === 1 ? '' : 's'}
								{/if}
								{#if previewDirty}
									<span class="ml-2 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium normal-case text-amber-800">Outdated — click Refresh</span>
								{/if}
							</div>
							<button
								type="button"
								class="rounded border border-border bg-surface px-2.5 py-1 text-xs hover:bg-surface-hover"
								onclick={() => void runPreview()}
								disabled={loadingPreview}
							>
								{loadingPreview ? 'Refreshing…' : 'Refresh Preview'}
							</button>
						</div>

						{#if preview?.truncated}
							<div class="rounded border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs text-amber-800">
								Results exceed the {preview.maxRows.toLocaleString()}-row limit and will be truncated. Add filters to narrow the export.
							</div>
						{/if}

						{#if preview && preview.sampleRows.length > 0}
							<div class="overflow-x-auto rounded border border-border">
								<table class="min-w-full divide-y divide-border text-xs">
									<thead class="bg-surface-muted text-left">
										<tr>
											{#each preview.columns as col (col.key)}
												<th class="whitespace-nowrap px-2 py-1.5 font-medium">{col.label}</th>
											{/each}
										</tr>
									</thead>
									<tbody class="divide-y divide-border">
										{#each preview.sampleRows as row, ri (ri)}
											<tr>
												{#each row as cell, ci (ci)}
													<td class="max-w-[200px] truncate px-2 py-1">{cell === null ? '—' : String(cell)}</td>
												{/each}
											</tr>
										{/each}
									</tbody>
								</table>
							</div>
						{:else if preview}
							<p class="text-xs text-text-muted italic">No matching records for the current scope.</p>
						{/if}
					</div>
				{/if}
			</div>

			<div class="flex flex-wrap items-center justify-end gap-2 border-t border-border bg-surface-muted px-5 py-3">
				<button
					type="button"
					class="rounded border border-border bg-surface px-3 py-1.5 text-sm hover:bg-surface-hover"
					onclick={onClose}
				>
					Cancel
				</button>
				<button
					type="button"
					class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
					disabled={!dataset || Boolean(downloading)}
					onclick={() => void handleDownload('csv')}
				>
					{downloading === 'csv' ? 'Exporting CSV…' : 'Download CSV'}
				</button>
				<button
					type="button"
					class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
					disabled={!dataset || Boolean(downloading)}
					onclick={() => void handleDownload('xlsx')}
				>
					{downloading === 'xlsx' ? 'Exporting Excel…' : 'Download Excel (.xlsx)'}
				</button>
				<button
					type="button"
					class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
					disabled={!dataset || Boolean(downloading)}
					onclick={() => void handleDownload('json')}
				>
					{downloading === 'json' ? 'Exporting JSON…' : 'Download JSON'}
				</button>
			</div>
		</div>
	</div>
{/if}
