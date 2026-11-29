<script lang="ts">
	import type { ApiClient } from '$lib/api';
	import PageHeader from '$components/PageHeader.svelte';
	import RevisionTimeline from '../../shared/revisions/RevisionTimeline.svelte';
	import RevisionDiffView from '../../shared/revisions/RevisionDiffView.svelte';
	import RestoreDialog from '../../shared/revisions/RestoreDialog.svelte';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	let targetType = $state<'template' | 'object' | 'site_home'>('template');
	let targetId = $state('1');
	let items = $state<Array<Record<string, any>>>([]);
	let nextCursor = $state<number | null>(null);
	let loading = $state(false);
	let error = $state('');
	let notice = $state('');

	let selectedNumber = $state<number | null>(null);
	let compareNumber = $state<number | null>(null);
	let diffData = $state<any>(null);
	let fromPreviewHtml = $state<string | null>(null);
	let toPreviewHtml = $state<string | null>(null);
	let loadingPreview = $state(false);

	let restoreOpen = $state(false);
	let restoring = $state(false);

	async function loadTarget(before: number | null = null) {
		const id = Number(targetId);
		if (!Number.isInteger(id) || id <= 0) {
			error = 'Enter a positive numeric target ID.';
			return;
		}
		loading = true;
		error = '';
		notice = '';
		try {
			const qs = new URLSearchParams({ limit: '50' });
			if (before !== null) qs.set('before', String(before));
			const data = await api.request<any>(`/content/revisions/${encodeURIComponent(targetType)}/${id}?${qs}`);
			items = before === null ? data.items : [...items, ...data.items];
			nextCursor = data.nextCursor ?? null;
			if (before === null) {
				selectedNumber = items[0]?.revisionNumber ?? null;
				compareNumber = null;
				diffData = null;
				if (selectedNumber !== null) {
					await loadDiff(selectedNumber, 'draft');
				}
			}
		} catch (e: any) {
			error = e?.message || 'Failed to load revisions';
			if (before === null) items = [];
		} finally {
			loading = false;
		}
	}

	async function loadDiff(fromNum: number, toRef: number | 'draft' = 'draft') {
		fromPreviewHtml = null;
		toPreviewHtml = null;
		const data = await api.request<any>(
			`/content/revisions/${encodeURIComponent(targetType)}/${Number(targetId)}/diff?from=${fromNum}&to=${toRef}`,
		);
		diffData = data.diff;
	}

	async function loadPreview() {
		if (selectedNumber === null) return;
		loadingPreview = true;
		try {
			const toTarget = compareNumber ?? selectedNumber;
			const [fromData, toData] = await Promise.all([
				api.request<any>(`/content/revisions/${encodeURIComponent(targetType)}/${Number(targetId)}/${selectedNumber}/preview`),
				api.request<any>(`/content/revisions/${encodeURIComponent(targetType)}/${Number(targetId)}/${toTarget}/preview`),
			]);
			fromPreviewHtml = fromData.html ?? '';
			toPreviewHtml = toData.html ?? '';
		} finally {
			loadingPreview = false;
		}
	}

	async function handleRestore(opts: { scope: 'both' | 'blocks' | 'settings'; note: string; publish: boolean }) {
		if (selectedNumber === null) return;
		restoring = true;
		error = '';
		try {
			const res = await api.request<any>(
				`/content/revisions/${encodeURIComponent(targetType)}/${Number(targetId)}/${selectedNumber}/restore`,
				{
					method: 'POST',
					body: JSON.stringify({ scope: opts.scope, note: opts.note, publish: opts.publish }),
				},
			);
			restoreOpen = false;
			notice = `Restored to revision #${selectedNumber} (new revision #${res.revisionNumber}).`;
			await loadTarget(null);
		} catch (e: any) {
			error = e?.message || 'Restore failed';
		} finally {
			restoring = false;
		}
	}
</script>

<PageHeader title="Content Revisions" description="Inspect immutable snapshots, compare diffs, and restore drafts." />

<form
	class="ik-admin-rev-picker"
	onsubmit={(e) => {
		e.preventDefault();
		void loadTarget(null);
	}}
>
	<label>
		<span>Target type</span>
		<select bind:value={targetType}>
			<option value="template">Template</option>
			<option value="object">Page / Object</option>
			<option value="site_home">Site home settings</option>
		</select>
	</label>
	<label>
		<span>Target ID</span>
		<input type="number" min="1" bind:value={targetId} required />
	</label>
	<button type="submit" disabled={loading}>Load history</button>
</form>

{#if error}<p class="ik-admin-rev-err" role="alert">{error}</p>{/if}
{#if notice}<p class="ik-admin-rev-ok" role="status">{notice}</p>{/if}

<div class="ik-admin-rev-layout">
	<div>
		<RevisionTimeline
			{items}
			{loading}
			{nextCursor}
			{selectedNumber}
			{compareNumber}
			onSelect={(n) => {
				selectedNumber = n;
				void loadDiff(n, compareNumber ?? 'draft');
			}}
			onSelectCompare={(n) => {
				compareNumber = compareNumber === n ? null : n;
				if (selectedNumber !== null) void loadDiff(selectedNumber, compareNumber ?? 'draft');
			}}
			onLoadMore={() => nextCursor && loadTarget(nextCursor)}
		/>
	</div>
	<div>
		{#if selectedNumber !== null}
			<div class="ik-admin-rev-toolbar">
				<button type="button" onclick={() => (restoreOpen = true)}>Restore #{selectedNumber}…</button>
			</div>
		{/if}
		<RevisionDiffView
			diff={diffData}
			fromLabel={selectedNumber ? `#${selectedNumber}` : 'From'}
			toLabel={compareNumber ? `#${compareNumber}` : 'Current draft'}
			{fromPreviewHtml}
			{toPreviewHtml}
			{loadingPreview}
			onLoadPreview={loadPreview}
		/>
	</div>
</div>

<RestoreDialog
	open={restoreOpen}
	revisionNumber={selectedNumber}
	supportsBlocks={targetType !== 'site_home'}
	canPublish={true}
	busy={restoring}
	onConfirm={handleRestore}
	onCancel={() => (restoreOpen = false)}
/>

<style>
	.ik-admin-rev-picker {
		display: flex;
		flex-wrap: wrap;
		gap: 12px;
		align-items: flex-end;
		margin-bottom: 16px;
	}
	.ik-admin-rev-picker label {
		display: flex;
		flex-direction: column;
		gap: 4px;
		font-size: 0.85rem;
	}
	.ik-admin-rev-picker select,
	.ik-admin-rev-picker input {
		padding: 7px 10px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #cbd5e1);
		background: var(--ik-panel-bg, #fff);
		color: inherit;
	}
	.ik-admin-rev-picker button,
	.ik-admin-rev-toolbar button {
		padding: 8px 14px;
		border-radius: 6px;
		border: 0;
		background: var(--ik-accent, #a6613c);
		color: #fff;
		cursor: pointer;
	}
	.ik-admin-rev-layout {
		display: grid;
		grid-template-columns: minmax(280px, 360px) 1fr;
		gap: 20px;
		align-items: start;
	}
	@media (max-width: 900px) {
		.ik-admin-rev-layout { grid-template-columns: 1fr; }
	}
	.ik-admin-rev-toolbar {
		margin-bottom: 12px;
	}
	.ik-admin-rev-err { color: #dc2626; }
	.ik-admin-rev-ok { color: #15803d; }
</style>
