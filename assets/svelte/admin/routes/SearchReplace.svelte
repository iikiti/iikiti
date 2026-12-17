<script lang="ts">
	import type { ApiClient } from '$lib/api';
	import PageHeader from '$components/PageHeader.svelte';
	import BatchProgress from '$components/BatchProgress.svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import { toggleAllMatches, toggleMatchSelection } from '../../shared/revisions/diffHelpers.js';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	let search = $state('');
	let replacement = $state('');
	let regex = $state(false);
	let caseSensitive = $state(false);
	let wholeWord = $state(false);
	let locales = $state('');
	let targetType = $state('');
	let targetId = $state('');
	let note = $state('');
	let publish = $state(false);

	let loading = $state(false);
	let applying = $state(false);
	let error = $state('');
	let preview = $state<any>(null);
	let selectedIds = $state<Set<string>>(new Set());
	let applyResult = $state<any>(null);

	async function runPreview() {
		loading = true;
		error = '';
		applyResult = null;
		try {
			const payload: Record<string, unknown> = {
				search,
				regex,
				caseSensitive,
				wholeWord,
			};
			if (locales.trim() !== '') {
				payload.locales = locales.split(',').map((s) => s.trim()).filter(Boolean);
			}
			if (targetType !== '' && targetId !== '') {
				payload.targetType = targetType;
				payload.targetId = Number(targetId);
			}
			const data = await api.request<any>('/content/search-replace/preview', {
				method: 'POST',
				body: JSON.stringify(payload),
			});
			preview = data;
			selectedIds = toggleAllMatches(new Set(), data.matches ?? [], true);
		} catch (e: any) {
			error = e?.message || 'Preview failed';
		} finally {
			loading = false;
		}
	}

	async function runApply() {
		if (!preview) return;
		applying = true;
		error = '';
		try {
			const allSelected = selectedIds.size === (preview.matches?.length ?? 0) && !preview.truncated;
			const selection = preview.truncated && selectedIds.size === (preview.matches?.length ?? 0)
				? 'all'
				: allSelected
					? 'all'
					: Array.from(selectedIds);
			applyResult = await api.request<any>('/content/search-replace/apply', {
				method: 'POST',
				body: JSON.stringify({
					previewId: preview.previewId,
					selection,
					replacement,
					note: note.trim() || null,
					publish,
				}),
			});
		} catch (e: any) {
			error = e?.message || 'Apply failed';
		} finally {
			applying = false;
		}
	}
</script>

<PageHeader title="Search & Replace" description="Dry-run preview and replace across content; every change writes a new revision." />

<form
	class="ik-sr-form"
	onsubmit={(e) => {
		e.preventDefault();
		void runPreview();
	}}
>
	<div class="ik-sr-grid">
		<label>
			<span>Search</span>
			<input type="text" bind:value={search} required placeholder="Text or regex…" />
		</label>
		<label>
			<span>Replace with</span>
			<input type="text" bind:value={replacement} placeholder="Replacement text" />
		</label>
		<label>
			<span>Locales (comma-separated, optional)</span>
			<input type="text" bind:value={locales} placeholder="e.g. en-CA, fr-CA" />
		</label>
		<label>
			<span>Target type (optional)</span>
			<select bind:value={targetType}>
				<option value="">All site content</option>
				<option value="template">Template</option>
				<option value="object">Page / Object</option>
				<option value="site_home">Site home</option>
			</select>
		</label>
		{#if targetType !== ''}
			<label>
				<span>Target ID</span>
				<input type="number" min="1" bind:value={targetId} />
			</label>
		{/if}
	</div>

	<div class="ik-sr-checks">
		<label><input type="checkbox" bind:checked={caseSensitive} /> Case-sensitive</label>
		<label><input type="checkbox" bind:checked={wholeWord} /> Whole word</label>
		<label><input type="checkbox" bind:checked={regex} /> Regular expression</label>
	</div>

	<button type="submit" disabled={loading}>{loading ? 'Scanning…' : 'Preview matches'}</button>
</form>

{#if error}<p class="ik-sr-err" role="alert">{error}</p>{/if}

{#if preview}
	<section class="ik-sr-preview" aria-label="Preview results">
		<p>
			Found <strong>{preview.totalMatches}</strong> match(es) across <strong>{preview.targetCount}</strong> target(s).
			{#if preview.truncated}<span>(Preview truncated at limit.)</span>{/if}
		</p>

		{#if preview.matches.length > 0}
			<div class="ik-sr-apply-bar">
				<input type="text" maxlength="1000" bind:value={note} placeholder="Change note (optional)" />
				<label><input type="checkbox" bind:checked={publish} /> Replace & publish</label>
				<button type="button" disabled={applying || selectedIds.size === 0} onclick={runApply}>
					{applying ? 'Applying…' : `Apply (${selectedIds.size})`}
				</button>
			</div>

			{#snippet selectAllHeader()}
				<input
					type="checkbox"
					aria-label="Select all"
					checked={selectedIds.size === preview.matches.length}
					onchange={(e) => {
						selectedIds = toggleAllMatches(selectedIds, preview.matches, (e.currentTarget as HTMLInputElement).checked);
					}}
				/>
			{/snippet}

			{#snippet selectRowCell(m: any)}
				<input
					type="checkbox"
					checked={selectedIds.has(m.matchId)}
					onchange={(e) => {
						selectedIds = toggleMatchSelection(selectedIds, m.matchId, (e.currentTarget as HTMLInputElement).checked);
					}}
				/>
			{/snippet}

			{#snippet fieldPathCell(m: any)}
				<code>{m.fieldPath}</code>
			{/snippet}

			{#snippet contextCell(m: any)}
				<span>{m.before}</span>
				<mark>{m.matched}</mark>
				<span>{m.after}</span>
			{/snippet}

			<DataTable
				data={preview.matches}
				columns={[
					{ key: 'select', label: '', sortable: false, header: selectAllHeader, cell: selectRowCell },
					{ key: 'targetLabel', label: 'Target', render: (_v, m) => `${m.targetLabel} (${m.targetType} #${m.targetId})` },
					{ key: 'fieldPath', label: 'Field', cell: fieldPathCell },
					{ key: 'locale', label: 'Locale', render: (_v, m) => m.locale ?? '—' },
					{ key: 'matched', label: 'Context', cell: contextCell },
				]}
				rowKey={(m) => m.matchId}
				emptyMessage="No matches found."
			/>
		{/if}
	</section>
{/if}

{#if applyResult}
	<section class="ik-sr-result" role="status">
		{#if applyResult.mode === 'batch'}
			<p>Queued batch job <code>{applyResult.batchJobId}</code> for {applyResult.targetCount} targets.</p>
			<BatchProgress {api} jobId={applyResult.batchJobId} />
		{:else}
			<p>
				Updated <strong>{applyResult.updatedTargets}</strong> target(s),
				<strong>{applyResult.replacedCount}</strong> replacement(s),
				<strong>{applyResult.staleTargets}</strong> stale skipped.
			</p>
		{/if}
	</section>
{/if}

<style>
	.ik-sr-form {
		display: flex;
		flex-direction: column;
		gap: 12px;
		margin-bottom: 16px;
	}
	.ik-sr-grid {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
		gap: 12px;
	}
	.ik-sr-grid label {
		display: flex;
		flex-direction: column;
		gap: 4px;
		font-size: 0.85rem;
	}
	.ik-sr-grid input,
	.ik-sr-grid select,
	.ik-sr-apply-bar input {
		padding: 7px 10px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #cbd5e1);
		background: var(--ik-panel-bg, #fff);
		color: inherit;
	}
	.ik-sr-checks {
		display: flex;
		flex-wrap: wrap;
		gap: 16px;
		font-size: 0.9rem;
	}
	.ik-sr-form button,
	.ik-sr-apply-bar button {
		align-self: flex-start;
		padding: 8px 14px;
		border-radius: 6px;
		border: 0;
		background: var(--ik-accent, #a6613c);
		color: #fff;
		cursor: pointer;
	}
	.ik-sr-apply-bar {
		display: flex;
		flex-wrap: wrap;
		gap: 10px;
		align-items: center;
		margin: 10px 0;
	}
	.ik-sr-err { color: #dc2626; }
</style>
