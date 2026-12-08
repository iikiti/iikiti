<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
		formId: number;
		etag: string;
		version: number;
		lockToken: string | null;
		tabId: string;
		isReadOnly: boolean;
		onRestored: () => Promise<void>;
	}

	let { api, formId, etag, version, lockToken, tabId, isReadOnly, onRestored }: Props = $props();

	let revisions = $state<any[]>([]);
	let checkpointNote = $state('');
	let diffResult = $state<any>(null);
	let error = $state('');

	async function load(): Promise<void> {
		error = '';
		try {
			const data = await api.get<{ revisions?: any[] }>(`/api/admin/plugins/iikiti-forms/forms/${formId}/revisions`);
			revisions = Array.isArray(data.revisions) ? data.revisions : [];
		} catch (e: any) {
			error = e?.message ?? 'Failed to load form revisions.';
		}
	}

	async function createCheckpoint(): Promise<void> {
		await api.post(`/api/admin/plugins/iikiti-forms/forms/${formId}/revisions/checkpoints`, {
			note: checkpointNote || 'Checkpoint',
		});
		checkpointNote = '';
		await load();
	}

	async function showDiff(revNumber: number): Promise<void> {
		diffResult = await api.get(`/api/admin/plugins/iikiti-forms/forms/${formId}/revisions/diff?from=${revNumber}&to=current`);
	}

	async function restore(revNumber: number): Promise<void> {
		const headers: Record<string, string> = { 'If-Match': etag || String(version) };
		if (lockToken) {
			headers['X-Editor-Lock-Token'] = lockToken;
			headers['X-Editor-Tab-Id'] = tabId;
		}
		await api.request(`/api/admin/plugins/iikiti-forms/forms/${formId}/revisions/${revNumber}/restore`, {
			method: 'POST',
			headers,
			body: JSON.stringify({ note: `Restored from revision #${revNumber}` }),
		});
		await onRestored();
		await load();
	}

	onMount(() => {
		void load();
	});
</script>

<section class="iikiti-form-revisions" aria-label="Form Revision History">
	<h3>Form Revision History</h3>
	{#if error}<p role="alert">{error}</p>{/if}
	<div>
		<input type="text" placeholder="Checkpoint note..." bind:value={checkpointNote} />
		<button type="button" onclick={createCheckpoint}>Save Checkpoint</button>
	</div>
	<ul>
		{#each revisions as rev (rev.revisionNumber)}
			<li>
				<strong>#{rev.revisionNumber}</strong> [{rev.kind}] by {rev.authorLabel ?? 'System'} ({rev.createdAt})
				{#if rev.changeNote} — <em>{rev.changeNote}</em>{/if}
				<button type="button" onclick={() => showDiff(rev.revisionNumber)}>Diff vs Current</button>
				<button type="button" disabled={isReadOnly} onclick={() => restore(rev.revisionNumber)}>Restore</button>
			</li>
		{/each}
	</ul>
	{#if diffResult}
		<pre>{JSON.stringify(diffResult.diff, null, 2)}</pre>
	{/if}
</section>
