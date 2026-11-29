<script lang="ts">
	import { onMount } from 'svelte';
	import { apiBase, apiToken, canPublish, editorConfig } from './state';
	import RevisionTimeline from '../shared/revisions/RevisionTimeline.svelte';
	import RevisionDiffView from '../shared/revisions/RevisionDiffView.svelte';
	import RestoreDialog from '../shared/revisions/RestoreDialog.svelte';

	let items = $state<Array<Record<string, any>>>([]);
	let nextCursor = $state<number | null>(null);
	let loading = $state(false);
	let error = $state('');
	let checkpointNote = $state('');
	let savingCheckpoint = $state(false);

	let selectedNumber = $state<number | null>(null);
	let compareNumber = $state<number | null>(null);
	let diffData = $state<any>(null);
	let fromPreviewHtml = $state<string | null>(null);
	let toPreviewHtml = $state<string | null>(null);
	let loadingPreview = $state(false);

	let restoreOpen = $state(false);
	let restoring = $state(false);

	const contextType = $derived(String($editorConfig['contextType'] ?? 'template'));
	const contextId = $derived(Number($editorConfig['contextId'] ?? 0));

	function headers(): Record<string, string> {
		return {
			'Content-Type': 'application/json',
			'X-AUTH-TOKEN': String($apiToken ?? ''),
		};
	}

	async function loadList(before: number | null = null) {
		if (!contextId) return;
		loading = true;
		error = '';
		try {
			const qs = new URLSearchParams({ limit: '25' });
			if (before !== null) qs.set('before', String(before));
			const res = await fetch(`${$apiBase}/content/revisions/${encodeURIComponent(contextType)}/${contextId}?${qs}`, {
				credentials: 'same-origin',
				headers: headers(),
			});
			const data = await res.json();
			if (!res.ok) throw new Error(data.error || 'Failed to load revisions');
			items = before === null ? data.items : [...items, ...data.items];
			nextCursor = data.nextCursor ?? null;
			if (selectedNumber === null && items.length > 0) {
				selectedNumber = items[0].revisionNumber;
				await loadDiff(selectedNumber, 'draft');
			}
		} catch (e: any) {
			error = e?.message || 'Failed to load revisions';
		} finally {
			loading = false;
		}
	}

	async function loadDiff(fromNum: number, toRef: number | 'draft' = 'draft') {
		fromPreviewHtml = null;
		toPreviewHtml = null;
		const res = await fetch(
			`${$apiBase}/content/revisions/${encodeURIComponent(contextType)}/${contextId}/diff?from=${fromNum}&to=${toRef}`,
			{ credentials: 'same-origin', headers: headers() },
		);
		const data = await res.json().catch(() => null);
		if (res.ok && data) diffData = data.diff;
	}

	async function loadPreview() {
		if (selectedNumber === null) return;
		loadingPreview = true;
		try {
			const toTarget = compareNumber ?? selectedNumber;
			const [fromRes, toRes] = await Promise.all([
				fetch(`${$apiBase}/content/revisions/${encodeURIComponent(contextType)}/${contextId}/${selectedNumber}/preview`, { credentials: 'same-origin', headers: headers() }),
				fetch(`${$apiBase}/content/revisions/${encodeURIComponent(contextType)}/${contextId}/${toTarget}/preview`, { credentials: 'same-origin', headers: headers() }),
			]);
			const [fromData, toData] = await Promise.all([fromRes.json(), toRes.json()]);
			fromPreviewHtml = fromData.html ?? '';
			toPreviewHtml = toData.html ?? '';
		} finally {
			loadingPreview = false;
		}
	}

	async function saveCheckpoint() {
		savingCheckpoint = true;
		error = '';
		try {
			const res = await fetch(`${$apiBase}/content/revisions/${encodeURIComponent(contextType)}/${contextId}/checkpoints`, {
				method: 'POST',
				credentials: 'same-origin',
				headers: headers(),
				body: JSON.stringify({ note: checkpointNote }),
			});
			const data = await res.json();
			if (!res.ok) throw new Error(data.error || 'Checkpoint failed');
			checkpointNote = '';
			await loadList(null);
		} catch (e: any) {
			error = e?.message || 'Checkpoint failed';
		} finally {
			savingCheckpoint = false;
		}
	}

	async function handleRestore(opts: { scope: 'both' | 'blocks' | 'settings'; note: string; publish: boolean }) {
		if (selectedNumber === null) return;
		restoring = true;
		error = '';
		try {
			const res = await fetch(
				`${$apiBase}/content/revisions/${encodeURIComponent(contextType)}/${contextId}/${selectedNumber}/restore`,
				{
					method: 'POST',
					credentials: 'same-origin',
					headers: headers(),
					body: JSON.stringify({ scope: opts.scope, note: opts.note, publish: opts.publish }),
				},
			);
			const data = await res.json();
			if (!res.ok) throw new Error(data.error || 'Restore failed');
			restoreOpen = false;
			window.location.reload();
		} catch (e: any) {
			error = e?.message || 'Restore failed';
		} finally {
			restoring = false;
		}
	}

	onMount(() => {
		void loadList(null);
	});
</script>

<div class="ik-editor-history">
	<div class="ik-editor-history__checkpoint">
		<input type="text" placeholder="Checkpoint note…" maxlength="1000" bind:value={checkpointNote} />
		<button type="button" disabled={savingCheckpoint} onclick={saveCheckpoint}>
			{savingCheckpoint ? 'Saving…' : 'Save checkpoint'}
		</button>
	</div>

	{#if error}
		<p class="ik-editor-history__err" role="alert">{error}</p>
	{/if}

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
		onLoadMore={() => nextCursor && loadList(nextCursor)}
	/>

	{#if selectedNumber !== null}
		<div class="ik-editor-history__actions">
			<button type="button" class="is-primary" onclick={() => (restoreOpen = true)}>
				Restore #{selectedNumber}…
			</button>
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

	<RestoreDialog
		open={restoreOpen}
		revisionNumber={selectedNumber}
		canPublish={Boolean($canPublish)}
		busy={restoring}
		onConfirm={handleRestore}
		onCancel={() => (restoreOpen = false)}
	/>
</div>

<style>
	.ik-editor-history {
		display: flex;
		flex-direction: column;
		gap: 12px;
		padding: 12px;
		overflow: auto;
	}
	.ik-editor-history__checkpoint {
		display: flex;
		gap: 6px;
	}
	.ik-editor-history__checkpoint input {
		flex: 1;
		min-width: 0;
		padding: 6px 8px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #cbd5e1);
		background: inherit;
		color: inherit;
	}
	.ik-editor-history__checkpoint button,
	.ik-editor-history__actions button {
		padding: 6px 10px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #cbd5e1);
		background: var(--ik-accent, #a6613c);
		border-color: var(--ik-accent, #a6613c);
		color: #fff;
		cursor: pointer;
		font-size: 0.85rem;
	}
	.ik-editor-history__err {
		color: #dc2626;
		font-size: 0.85rem;
		margin: 0;
	}
</style>
