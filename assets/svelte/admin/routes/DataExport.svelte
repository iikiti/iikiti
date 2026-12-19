<script lang="ts">
	import { onMount } from 'svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import ConditionGroupEditor from '../../shared/components/export/ConditionGroupEditor.svelte';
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
	} from '../../shared/lib/exportClient';

	interface Props {
		api?: ExportApiLike;
	}

	let { api }: Props = $props();

	let datasets = $state<ExportDatasetMeta[]>([]);
	let activeKey = $state<string>('');
	let mode = $state<ExportMode>('all');
	let conditions = $state<ConditionGroupNode>(createEmptyGroup('and'));
	let selectedColumns = $state<string[]>([]);
	let preview = $state<ExportPreviewResponse | null>(null);
	let previewDirty = $state(false);
	let loading = $state(true);
	let loadingPreview = $state(false);
	let downloading = $state<ExportFormat | null>(null);
	let error = $state('');
	let notice = $state('');
	let previewSeq = 0;

	const activeDataset = $derived(datasets.find((d) => d.key === activeKey) ?? null);
	const groupedDatasets = $derived.by(() => {
		const groups = new Map<string, ExportDatasetMeta[]>();
		for (const ds of datasets) {
			const list = groups.get(ds.group) ?? [];
			list.push(ds);
			groups.set(ds.group, list);
		}
		return Array.from(groups.entries());
	});

	function getDeepLinkedDataset(): string | null {
		if (typeof window === 'undefined') return null;
		const hash = window.location.hash;
		const qIdx = hash.indexOf('?');
		if (qIdx === -1) return null;
		const params = new URLSearchParams(hash.slice(qIdx + 1));
		return params.get('dataset');
	}

	function selectDataset(ds: ExportDatasetMeta): void {
		activeKey = ds.key;
		selectedColumns = ds.fields.filter((f) => f.defaultSelected).map((f) => f.key);
		mode = 'all';
		conditions = createEmptyGroup('and');
		preview = null;
		previewDirty = false;
		error = '';
		notice = '';
		void runPreview();
	}

	function handleHashChange(): void {
		const linked = getDeepLinkedDataset();
		if (linked && linked !== activeKey) {
			const match = datasets.find((d) => d.key === linked);
			if (match) selectDataset(match);
		}
	}

	async function loadDatasets(): Promise<void> {
		loading = true;
		error = '';
		try {
			datasets = await fetchExportDatasets(api);
			if (datasets.length === 0) return;
			const linked = getDeepLinkedDataset();
			const target = (linked && datasets.find((d) => d.key === linked)) || datasets[0];
			selectDataset(target);
		} catch (e) {
			error = e instanceof Error ? e.message : 'Unable to load export datasets.';
		} finally {
			loading = false;
		}
	}

	async function runPreview(): Promise<void> {
		if (!activeDataset) return;
		const seq = ++previewSeq;
		loadingPreview = true;
		error = '';
		try {
			const res = await previewExport(
				{
					dataset: activeDataset.key,
					mode,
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
		if (!activeDataset || downloading) return;
		downloading = format;
		error = '';
		notice = '';
		try {
			const filename = await downloadExport(
				{
					dataset: activeDataset.key,
					format,
					mode,
					conditions: mode === 'filtered' ? conditions : undefined,
					columns: selectedColumns,
				},
				api,
			);
			notice = `Downloaded ${filename}.`;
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

	onMount(() => {
		void loadDatasets();
		window.addEventListener('hashchange', handleHashChange);
		return () => window.removeEventListener('hashchange', handleHashChange);
	});
</script>

<PageHeader
	title="Data Export"
	description="Export core objects, custom content types, events, attendees, orders, products, forms, and comments as CSV, Excel (.xlsx), or JSON."
/>

{#if error}
	<div class="mb-4 rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{error}</div>
{/if}
{#if notice}
	<div class="mb-4 rounded border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{notice}</div>
{/if}

{#if loading}
	<p class="text-sm text-text-muted">Loading available datasets…</p>
{:else if datasets.length === 0}
	<div class="rounded border border-border bg-surface p-6 text-center text-sm text-text-muted">
		No exportable datasets are available for your permissions on this site.
	</div>
{:else}
	<div class="grid gap-4 lg:grid-cols-[260px_1fr]">
		<aside class="space-y-3 rounded border border-border bg-surface p-3">
			{#each groupedDatasets as [groupName, items] (groupName)}
				<div class="space-y-1">
					<div class="px-2 text-xs font-semibold uppercase tracking-wide text-text-muted">{groupName}</div>
					{#each items as ds (ds.key)}
						<button
							type="button"
							aria-current={activeKey === ds.key ? 'true' : undefined}
							class="w-full rounded px-2 py-1.5 text-left text-sm {activeKey === ds.key ? 'bg-surface-muted font-semibold' : 'hover:bg-surface-hover'}"
							onclick={() => selectDataset(ds)}
						>
							{ds.label}
						</button>
					{/each}
				</div>
			{/each}
		</aside>

		{#if activeDataset}
			<section class="space-y-4 rounded border border-border bg-surface p-4">
				<div class="flex flex-wrap items-start justify-between gap-3">
					<div>
						<h2 class="text-lg font-semibold">{activeDataset.label}</h2>
						<p class="text-xs text-text-muted">{activeDataset.description}</p>
					</div>
					<div class="flex flex-wrap gap-2">
						<button
							type="button"
							class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
							disabled={Boolean(downloading)}
							onclick={() => void handleDownload('csv')}
						>
							{downloading === 'csv' ? 'Exporting…' : 'Download CSV'}
						</button>
						<button
							type="button"
							class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
							disabled={Boolean(downloading)}
							onclick={() => void handleDownload('xlsx')}
						>
							{downloading === 'xlsx' ? 'Exporting…' : 'Download Excel (.xlsx)'}
						</button>
						<button
							type="button"
							class="rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover disabled:opacity-50"
							disabled={Boolean(downloading)}
							onclick={() => void handleDownload('json')}
						>
							{downloading === 'json' ? 'Exporting…' : 'Download JSON'}
						</button>
					</div>
				</div>

				<fieldset class="space-y-1">
					<legend class="text-xs font-semibold uppercase tracking-wide text-text-muted">Scope</legend>
					<div class="flex gap-4 text-sm">
						<label class="flex cursor-pointer items-center gap-1.5">
							<input type="radio" name="hub-export-mode" value="all" bind:group={mode} onchange={() => (previewDirty = true)} />
							All entries
						</label>
						<label class="flex cursor-pointer items-center gap-1.5">
							<input type="radio" name="hub-export-mode" value="filtered" bind:group={mode} onchange={() => (previewDirty = true)} />
							Filtered (Visual Conditional Editor)
						</label>
					</div>
				</fieldset>

				{#if mode === 'filtered'}
					<ConditionGroupEditor
						group={conditions}
						fields={activeDataset.fields}
						onchange={(next) => {
							conditions = next;
							previewDirty = true;
						}}
					/>
				{/if}

				<div class="space-y-2">
					<div class="flex items-center justify-between">
						<span class="text-xs font-semibold uppercase tracking-wide text-text-muted">
							Columns ({selectedColumns.length}/{activeDataset.fields.length})
						</span>
						<div class="flex gap-2 text-xs">
							<button type="button" class="underline" onclick={() => { selectedColumns = activeDataset.fields.map((f) => f.key); previewDirty = true; }}>Select All</button>
							<button type="button" class="underline" onclick={() => { selectedColumns = activeDataset.fields.filter((f) => f.defaultSelected).map((f) => f.key); previewDirty = true; }}>Defaults</button>
						</div>
					</div>
					<div class="grid grid-cols-2 gap-1.5 rounded border border-border bg-surface-muted p-3 sm:grid-cols-3 md:grid-cols-4">
						{#each activeDataset.fields as field (field.key)}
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
						<span class="text-xs font-semibold uppercase tracking-wide text-text-muted">
							Live Preview
							{#if preview}
								— {preview.totalMatching.toLocaleString()} matching row{preview.totalMatching === 1 ? '' : 's'}
							{/if}
							{#if previewDirty}
								<span class="ml-2 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium normal-case text-amber-800">Outdated — click Refresh</span>
							{/if}
						</span>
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
							Matches exceed the {preview.maxRows.toLocaleString()}-row limit and will be truncated.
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
						<p class="text-xs text-text-muted italic">No matching records.</p>
					{/if}
				</div>
			</section>
		{/if}
	</div>
{/if}
