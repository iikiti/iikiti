<script lang="ts">
	import {
		apiBase,
		apiSiteHost,
		apiSiteScheme,
		apiToken,
		publishingConfig,
		publishingStatus,
		previewLinksModalOpen,
		refreshPublishingStatus,
		selectPublishingWorkflow,
		applyPublishingTransition,
		schedulePublishing,
		cancelPublishingSchedule,
		reopenArchivedPublishing,
	} from './state';
	import { ApiClient } from '$lib/api';
	import { toLocalDateTimeInput, fromLocalDateTimeInput, formatLocalDateTime } from '$lib/publishingDate';
	import ImpactGraphModal from '$components/ImpactGraphModal.svelte';
	import BrokenReferencesBanner from '$components/BrokenReferencesBanner.svelte';

	interface TransitionOption {
		name: string;
		metadata?: { label?: string; [key: string]: unknown };
	}

	let busy = $state(false);
	let comment = $state('');
	let publishAt = $state('');
	let unpublishAt = $state('');
	let selectedWorkflowId = $state('');
	let lastSyncedPublishAt = $state<string | null>(null);
	let lastSyncedUnpublishAt = $state<string | null>(null);

	const status = $derived($publishingStatus || $publishingConfig?.status || null);
	const allowedWorkflows = $derived(status?.allowedWorkflows || []);
	const enabledTransitions = $derived<TransitionOption[]>(
		(status?.enabledTransitions || []).map((t: string | TransitionOption) =>
			typeof t === 'string' ? { name: t } : t,
		),
	);
	const allowEditorSelection = $derived(Boolean(status?.allowEditorSelection));
	const supportsUnpublish = $derived(status?.supportsUnpublish !== false);
	const canSubmitSchedule = $derived(
		Boolean(publishAt) || (Boolean(status?.isLive) && supportsUnpublish && Boolean(unpublishAt)),
	);

	$effect(() => {
		if (status?.activeWorkflow?.id) {
			selectedWorkflowId = String(status.activeWorkflow.id);
		}
		const serverPublish = status?.publishAt ?? null;
		if (serverPublish !== lastSyncedPublishAt) {
			lastSyncedPublishAt = serverPublish;
			publishAt = toLocalDateTimeInput(serverPublish);
		}
		const serverUnpublish = status?.unpublishAt ?? null;
		if (serverUnpublish !== lastSyncedUnpublishAt) {
			lastSyncedUnpublishAt = serverUnpublish;
			unpublishAt = toLocalDateTimeInput(serverUnpublish);
		}
	});

	async function runAction(fn: () => Promise<unknown>) {
		if (busy) return;
		busy = true;
		try {
			await fn();
		} finally {
			busy = false;
		}
	}

	function handleWorkflowChange(event: Event) {
		const val = (event.currentTarget as HTMLSelectElement).value;
		if (!val) return;
		runAction(() => selectPublishingWorkflow(Number(val)));
	}

	let pendingUnpublish = $state<{ name: string; payload: Record<string, unknown> } | null>(null);

	function handleTransition(name: string) {
		const payload: Record<string, unknown> = {};
		if (comment.trim()) payload.note = comment.trim();
		if (name === 'schedule' || name === 'reschedule') {
			const pIso = fromLocalDateTimeInput(publishAt);
			if (pIso) payload.publishAt = pIso;
			payload.unpublishAt = supportsUnpublish ? fromLocalDateTimeInput(unpublishAt) : null;
		}
		if (name === 'unpublish' || name === 'archive') {
			pendingUnpublish = { name, payload };
			return;
		}
		runAction(async () => {
			const ok = await applyPublishingTransition(name, payload);
			if (ok) comment = '';
		});
	}

	const refApiClient = $derived(
		$apiToken ? new ApiClient($apiToken, $apiBase || '/api', false, $apiSiteHost || '', $apiSiteScheme || 'https') : null,
	);

	async function confirmPendingUnpublish(opts: { force: boolean }) {
		const pending = pendingUnpublish;
		if (!pending) return;
		const payload = opts.force ? { ...pending.payload, force: true } : pending.payload;
		const ok = await applyPublishingTransition(pending.name, payload);
		if (ok) {
			comment = '';
			pendingUnpublish = null;
		} else {
			throw new Error('Failed to apply transition. Review impact and try again.');
		}
	}

	function handleScheduleSave(event: Event) {
		event.preventDefault();
		const pIso = fromLocalDateTimeInput(publishAt);
		const uIso = supportsUnpublish ? fromLocalDateTimeInput(unpublishAt) : null;
		if (!pIso && !(status?.isLive && uIso)) return;
		runAction(() => schedulePublishing(pIso, uIso));
	}
</script>

<div class="iikiti-publishing-panel">
	{#if !status}
		<p class="iikiti-publishing-panel__empty">Editorial workflow is not active for this item.</p>
	{:else}
		<div class="iikiti-publishing-panel__header">
			<span class="iikiti-publishing-badge iikiti-publishing-badge--{status.lifecycleState}" data-live={status.isLive ? 'true' : 'false'}>
				{status.lifecycleState}
			</span>
			<button type="button" class="iikiti-publishing-panel__refresh" disabled={busy} onclick={() => runAction(refreshPublishingStatus)}>
				Refresh
			</button>
		</div>

		{#if status.scheduleLastError || status.isHalted}
			<div class="iikiti-publishing-panel__alert" role="alert">
				<strong>{status.isHalted ? 'Scheduled action halted' : 'Last schedule error'}:</strong>
				<div>{status.scheduleLastError || 'Maximum retry attempts reached.'}</div>
				{#if status.scheduleNextRetryAt && !status.isHalted}
					<div class="iikiti-publishing-panel__meta">Next retry: {formatLocalDateTime(status.scheduleNextRetryAt)}</div>
				{/if}
			</div>
		{/if}

		{#if status.activeWorkflow}
			<div class="iikiti-publishing-panel__field">
				<span class="iikiti-publishing-panel__label">Workflow</span>
				{#if allowEditorSelection && allowedWorkflows.length > 1}
					<select value={selectedWorkflowId} disabled={busy} onchange={handleWorkflowChange}>
						{#each allowedWorkflows as wf (wf.id)}
							<option value={String(wf.id)}>{wf.name} ({wf.key})</option>
						{/each}
					</select>
				{:else}
					<div class="iikiti-publishing-panel__value">{status.activeWorkflow.name}</div>
				{/if}
			</div>
		{/if}

		<div class="iikiti-publishing-panel__field">
			<label for="iikiti-publishing-comment" class="iikiti-publishing-panel__label">Editorial note</label>
			<textarea id="iikiti-publishing-comment" rows="2" bind:value={comment} placeholder="Optional note for reviewers or history"></textarea>
		</div>

		{#if enabledTransitions.length > 0}
			<div class="iikiti-publishing-panel__actions">
				{#each enabledTransitions as t (t.name)}
					<button
						type="button"
						class="iikiti-publishing-panel__btn"
						class:iikiti-publishing-panel__btn--primary={t.name === 'publish_now' || t.name === 'approve' || t.name === 'submit_for_review'}
						disabled={busy}
						onclick={() => handleTransition(t.name)}
					>
						{t.metadata?.label || t.name.replace(/_/g, ' ')}
					</button>
				{/each}
			</div>
		{/if}

		{#if status.lifecycleState === 'archived'}
			<button type="button" class="iikiti-publishing-panel__btn" disabled={busy} onclick={() => runAction(reopenArchivedPublishing)}>
				Reopen as draft
			</button>
		{/if}

		<form class="iikiti-publishing-panel__schedule" onsubmit={handleScheduleSave}>
			<div class="iikiti-publishing-panel__label">Schedule</div>
			<label class="iikiti-publishing-panel__sublabel">
				Publish at
				<input type="datetime-local" bind:value={publishAt} />
			</label>
			{#if supportsUnpublish}
				<label class="iikiti-publishing-panel__sublabel">
					Unpublish at (optional)
					<input type="datetime-local" bind:value={unpublishAt} />
				</label>
			{/if}
			<div class="iikiti-publishing-panel__row">
				<button type="submit" class="iikiti-publishing-panel__btn" disabled={busy || !canSubmitSchedule}>
					{status.lifecycleState === 'scheduled' ? 'Update schedule' : 'Set schedule'}
				</button>
				{#if status.publishAt}
					<button type="button" class="iikiti-publishing-panel__btn" disabled={busy} onclick={() => runAction(() => cancelPublishingSchedule('all'))}>
						Cancel schedule
					</button>
				{:else if status.unpublishAt}
					<button type="button" class="iikiti-publishing-panel__btn" disabled={busy} onclick={() => runAction(() => cancelPublishingSchedule('unpublish'))}>
						Clear unpublish
					</button>
				{/if}
			</div>
		</form>

		<div class="iikiti-publishing-panel__footer">
			<button type="button" class="iikiti-publishing-panel__btn" onclick={() => previewLinksModalOpen.set(true)}>
				Share preview links
			</button>
		</div>
	{/if}

	{#if $publishingConfig?.objectId && $publishingConfig?.objectType}
		<BrokenReferencesBanner
			sourceType={$publishingConfig.objectType}
			sourceId={$publishingConfig.objectId}
			apiClient={refApiClient}
		/>
		<ImpactGraphModal
			open={pendingUnpublish !== null}
			targetType={$publishingConfig.objectType}
			targetId={$publishingConfig.objectId}
			action={pendingUnpublish?.name === 'archive' ? 'archive' : 'unpublish'}
			apiClient={refApiClient}
			onConfirm={confirmPendingUnpublish}
			onClose={() => (pendingUnpublish = null)}
		/>
	{/if}
</div>

<style>
	.iikiti-publishing-panel {
		padding: 12px;
		display: flex;
		flex-direction: column;
		gap: 12px;
		font-size: 0.9rem;
	}
	.iikiti-publishing-panel__header {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 8px;
	}
	.iikiti-publishing-badge {
		display: inline-block;
		padding: 3px 8px;
		border-radius: 999px;
		font-size: 0.78rem;
		font-weight: 600;
		text-transform: capitalize;
		background: var(--ik-badge-bg, #e5e7eb);
		color: var(--ik-badge-text, #1f2937);
	}
	.iikiti-publishing-badge[data-live='true'] {
		background: #dcfce7;
		color: #166534;
	}
	.iikiti-publishing-panel__alert {
		padding: 8px 10px;
		border-radius: 6px;
		background: #fee2e2;
		color: #991b1b;
		font-size: 0.8rem;
		display: flex;
		flex-direction: column;
		gap: 4px;
	}
	.iikiti-publishing-panel__meta {
		opacity: 0.85;
	}
	.iikiti-publishing-panel__field,
	.iikiti-publishing-panel__schedule {
		display: flex;
		flex-direction: column;
		gap: 6px;
	}
	.iikiti-publishing-panel__label {
		font-weight: 600;
		font-size: 0.8rem;
		opacity: 0.85;
	}
	.iikiti-publishing-panel__sublabel {
		display: flex;
		flex-direction: column;
		gap: 4px;
		font-size: 0.8rem;
	}
	.iikiti-publishing-panel__actions,
	.iikiti-publishing-panel__row {
		display: flex;
		flex-wrap: wrap;
		gap: 6px;
	}
	.iikiti-publishing-panel__btn,
	.iikiti-publishing-panel__refresh {
		padding: 6px 10px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #d1d5db);
		background: var(--ik-btn-bg, #fff);
		color: inherit;
		cursor: pointer;
		text-transform: capitalize;
		font-size: 0.82rem;
	}
	.iikiti-publishing-panel__btn--primary {
		background: var(--ik-accent, #945231);
		color: #fff;
		border-color: transparent;
	}
	.iikiti-publishing-panel__btn:disabled {
		opacity: 0.5;
		cursor: not-allowed;
	}
	.iikiti-publishing-panel textarea,
	.iikiti-publishing-panel select,
	.iikiti-publishing-panel input {
		width: 100%;
		padding: 6px 8px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #d1d5db);
		background: var(--ik-input-bg, #fff);
		color: inherit;
		font: inherit;
	}
</style>
