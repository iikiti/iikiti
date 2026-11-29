<script lang="ts">
	import ModalDialog from '$components/ModalDialog.svelte';
	import {
		saveReusableBlockDialog,
		closeSaveReusableBlockDialog,
		saveReusableBlock,
		editorConfig,
	} from './state';

	const dialogState = $derived($saveReusableBlockDialog);
	const canManageGlobal = $derived(Boolean($editorConfig['isGlobalAdmin'] || $editorConfig['canManageGlobalReusableBlocks']));

	let title = $state('');
	let kind = $state<'synced' | 'pattern'>('synced');
	let category = $state('general');
	let description = $state('');
	let scope = $state<'site' | 'global'>('site');
	let saving = $state(false);
	let error = $state('');

	$effect(() => {
		if (dialogState) {
			title = '';
			kind = dialogState.kind === 'pattern' ? 'pattern' : 'synced';
			category = 'general';
			description = '';
			scope = 'site';
			error = '';
		}
	});

	async function handleSubmit(event: SubmitEvent) {
		event.preventDefault();
		if (!dialogState || saving) return;
		const trimmed = title.trim();
		if (!trimmed) {
			error = 'Title is required.';
			return;
		}
		saving = true;
		error = '';
		try {
			await saveReusableBlock({
				nodeId: dialogState.nodeId,
				title: trimmed,
				kind,
				category: category.trim() || 'general',
				description: description.trim() || undefined,
				scope: canManageGlobal ? scope : 'site',
			});
			closeSaveReusableBlockDialog();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to save reusable block.';
		} finally {
			saving = false;
		}
	}
</script>

{#if dialogState}
	<ModalDialog
		title={kind === 'synced' ? 'Save as Synced Component' : 'Save as Starter Pattern'}
		open
		width={420}
		closeable={!saving}
		onClose={() => { if (!saving) closeSaveReusableBlockDialog(); }}
	>
		<form class="iikiti-save-reusable" onsubmit={handleSubmit}>
			{#if error}
				<p class="iikiti-save-reusable__error" role="alert">{error}</p>
			{/if}

			<label class="iikiti-save-reusable__field">
				<span>Title</span>
				<input type="text" bind:value={title} placeholder="e.g. Hero CTA Banner" required />
			</label>

			<label class="iikiti-save-reusable__field">
				<span>Type</span>
				<select bind:value={kind}>
					<option value="synced">Synced Component (edit once, update everywhere)</option>
					<option value="pattern">Starter Pattern (detached copy)</option>
				</select>
			</label>

			<label class="iikiti-save-reusable__field">
				<span>Category</span>
				<input type="text" bind:value={category} placeholder="general" />
			</label>

			<label class="iikiti-save-reusable__field">
				<span>Description (optional)</span>
				<textarea rows="2" bind:value={description}></textarea>
			</label>

			{#if canManageGlobal}
				<label class="iikiti-save-reusable__field">
					<span>Scope</span>
					<select bind:value={scope}>
						<option value="site">Current site only</option>
						<option value="global">Global (shared across all sites)</option>
					</select>
				</label>
			{/if}

			<div class="iikiti-save-reusable__actions">
				<button type="button" class="iikiti-btn" onclick={closeSaveReusableBlockDialog} disabled={saving}>Cancel</button>
				<button type="submit" class="iikiti-btn iikiti-btn--primary" disabled={saving}>
					{saving ? 'Saving…' : 'Save'}
				</button>
			</div>
		</form>
	</ModalDialog>
{/if}

<style>
	.iikiti-save-reusable {
		display: flex;
		flex-direction: column;
		gap: 12px;
	}
	.iikiti-save-reusable__field {
		display: flex;
		flex-direction: column;
		gap: 4px;
		font-size: 0.92rem;
	}
	.iikiti-save-reusable__field input,
	.iikiti-save-reusable__field select,
	.iikiti-save-reusable__field textarea {
		padding: 6px 8px;
		border: 1px solid var(--ik-panel-border, #d1d5db);
		border-radius: 6px;
		font: inherit;
		background: var(--ik-panel-bg, #ffffff);
		color: var(--ik-panel-text, #111827);
	}
	.iikiti-save-reusable__error {
		margin: 0;
		padding: 8px 10px;
		border-radius: 6px;
		background: #fef2f2;
		color: #b91c1c;
		font-size: 0.9rem;
	}
	.iikiti-save-reusable__actions {
		display: flex;
		justify-content: flex-end;
		gap: 8px;
		margin-top: 4px;
	}
</style>
