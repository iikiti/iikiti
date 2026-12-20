<script lang="ts">
	import ModalDialog from './ModalDialog.svelte';
	import Badge from './Badge.svelte';
	import Button from './Button.svelte';
	import LoadingState from './LoadingState.svelte';
	import { sanitizeAdminHref } from '../lib/referenceUrl.js';
	import type { ApiClient } from '../lib/api.js';

	type ImpactAction = 'delete' | 'unpublish' | 'disable' | 'archive' | 'rename' | 'inspect';

	interface ImpactItem {
		sourceType: string;
		sourceId: string;
		sourceLabel: string;
		sourceStatus: string;
		sourceIsLive: boolean;
		sourceSiteName?: string | null;
		adminUrl?: string | null;
		editorUrl?: string | null;
		relationType: string;
		fieldPath: string;
		isDraft: boolean;
		isBroken: boolean;
		brokenReason?: string | null;
		federated?: boolean;
	}

	interface ImpactReport {
		targetType: string;
		targetId: string;
		action: ImpactAction;
		totalCount: number;
		liveCount: number;
		draftCount: number;
		severity: 'none' | 'info' | 'warning' | 'blocking';
		blocking: boolean;
		autoRedirectEnabled: boolean;
		items: ImpactItem[];
	}

	let {
		open = false,
		targetType,
		targetId,
		targetLabel = '',
		action = 'inspect' as ImpactAction,
		confirmLabel = '',
		extraWarning = '',
		detachOption = false,
		allSites = false,
		requireForce = false,
		onConfirm,
		onClose,
		apiClient = null,
	}: {
		open: boolean;
		targetType: string;
		targetId: string | number;
		targetLabel?: string;
		action?: ImpactAction;
		confirmLabel?: string;
		extraWarning?: string;
		detachOption?: boolean;
		allSites?: boolean;
		requireForce?: boolean;
		onConfirm?: (opts: { force: boolean; detach?: boolean }) => void | Promise<void>;
		onClose: () => void;
		apiClient?: ApiClient | null;
	} = $props();

	let loading = $state(false);
	let error = $state('');
	let confirmError = $state('');
	let report = $state<ImpactReport | null>(null);
	let filterText = $state('');
	let confirmedForce = $state(false);
	let useDetach = $state(false);
	let submitting = $state(false);
	let loadSeq = 0;

	const isInspect = $derived(action === 'inspect');
	const displayTitle = $derived.by(() => {
		const name = targetLabel || `${targetType.replace(/_/g, ' ')} #${targetId}`;
		switch (action) {
			case 'delete':
				return `Delete ${name}`;
			case 'unpublish':
				return `Unpublish ${name}`;
			case 'disable':
				return `Disable ${name}`;
			case 'archive':
				return `Archive ${name}`;
			case 'rename':
				return `Rename / Move ${name}`;
			default:
				return `Used By — ${name}`;
		}
	});

	const resolvedConfirmLabel = $derived(
		confirmLabel ||
			(action === 'delete'
				? 'Delete'
				: action === 'unpublish'
					? 'Unpublish'
					: action === 'disable'
						? 'Disable'
						: action === 'archive'
							? 'Archive'
							: 'Continue'),
	);

	const hasNonFederatedLiveRefs = $derived.by(() =>
		(report?.items ?? []).some((item) => !item.federated && !item.isDraft),
	);

	const needsForceAcknowledgement = $derived(
		Boolean(requireForce) ||
			Boolean(report?.blocking && (!(detachOption && useDetach) || hasNonFederatedLiveRefs)),
	);

	const filteredItems = $derived.by(() => {
		const items = report?.items ?? [];
		const q = filterText.trim().toLowerCase();
		if (!q) return items;
		return items.filter(
			(item) =>
				item.sourceLabel.toLowerCase().includes(q) ||
				item.sourceType.toLowerCase().includes(q) ||
				item.relationType.toLowerCase().includes(q) ||
				item.fieldPath.toLowerCase().includes(q),
		);
	});

	const canSubmit = $derived.by(() => {
		if (isInspect || loading || submitting) return false;
		if (error) return false;
		if (!report) return false;
		if (needsForceAcknowledgement && !confirmedForce) {
			return false;
		}
		return true;
	});

	async function loadImpact() {
		if (!open || !targetType || targetId === '' || targetId === null || targetId === undefined) {
			return;
		}
		const seq = ++loadSeq;
		loading = true;
		error = '';
		confirmError = '';
		report = null;
		confirmedForce = false;
		useDetach = false;
		filterText = '';

		if (!apiClient) {
			error = 'Authenticated API client is unavailable.';
			loading = false;
			return;
		}

		try {
			const data = await apiClient.getReferenceImpact(targetType, String(targetId), action, { allSites });
			if (seq !== loadSeq) return;
			report = data as ImpactReport;
		} catch (err: any) {
			if (seq !== loadSeq) return;
			error = err?.body?.error || err?.message || 'Failed to load impact analysis.';
		} finally {
			if (seq === loadSeq) {
				loading = false;
			}
		}
	}

	$effect(() => {
		if (open) {
			void targetType;
			void targetId;
			void action;
			void allSites;
			void loadImpact();
		} else {
			loadSeq++;
			report = null;
			error = '';
			confirmError = '';
			filterText = '';
			confirmedForce = false;
			useDetach = false;
		}
	});

	async function handleConfirm() {
		if (!onConfirm || !canSubmit) return;
		submitting = true;
		confirmError = '';
		try {
			await onConfirm({
				force: Boolean((report?.blocking || requireForce) && confirmedForce),
				detach: detachOption ? useDetach : undefined,
			});
		} catch (err: any) {
			confirmError = err?.body?.error || err?.message || 'Action failed.';
		} finally {
			submitting = false;
		}
	}
</script>

<ModalDialog {open} title={displayTitle} width={680} {onClose}>
	<div class="space-y-4 text-sm">
		{#if extraWarning}
			<div role="status" class="rounded-md border border-warning/40 bg-warning-subtle/50 px-3 py-2 text-warning-dark">
				{extraWarning}
			</div>
		{/if}

		{#if confirmError}
			<div role="alert" class="rounded-md border border-danger/40 bg-danger-subtle/50 px-3 py-2 text-danger">
				{confirmError}
			</div>
		{/if}

		{#if loading}
			<LoadingState label="Analyzing cross-entity dependencies…" />
		{:else if error}
			<div role="alert" class="rounded-md border border-danger/40 bg-danger-subtle/50 px-3 py-2 text-danger">
				<div class="font-medium">Impact check failed</div>
				<div class="mt-1 text-xs">{error}</div>
				<div class="mt-2">
					<Button size="sm" variant="secondary" onclick={loadImpact}>Retry</Button>
				</div>
			</div>
		{:else if report}
			<div class="flex flex-wrap items-center gap-2">
				<Badge status={report.liveCount > 0 ? 'danger' : 'success'}>
					{report.liveCount} Live
				</Badge>
				<Badge status={report.draftCount > 0 ? 'warning' : 'info'}>
					{report.draftCount} Draft
				</Badge>
				<Badge status="info" outline={true}>
					{report.totalCount} Total
				</Badge>
				{#if report.autoRedirectEnabled}
					<Badge status="success" outline={true}>
						Auto-redirect enabled
					</Badge>
				{/if}
			</div>

			{#if report.totalCount === 0}
				<div class="rounded-md border border-border bg-surface px-3 py-4 text-center text-text-muted">
					No other entities currently reference this item.
				</div>
			{:else}
				<div class="flex items-center justify-between gap-2">
					<input
						type="search"
						aria-label="Filter referencing items"
						bind:value={filterText}
						placeholder="Filter referencing items…"
						class="w-full rounded border border-border bg-surface px-2.5 py-1.5 text-xs"
					/>
				</div>

				<div class="max-h-64 overflow-y-auto rounded-md border border-border">
					<table class="w-full text-left text-xs" aria-label="Referencing entities">
						<thead class="sticky top-0 bg-surface-muted text-text-muted">
							<tr>
								<th scope="col" class="px-3 py-2 font-medium">Type</th>
								<th scope="col" class="px-3 py-2 font-medium">Entity</th>
								<th scope="col" class="px-3 py-2 font-medium">Context</th>
								<th scope="col" class="px-3 py-2 font-medium">State</th>
								<th scope="col" class="px-3 py-2 font-medium text-right">Open</th>
							</tr>
						</thead>
						<tbody class="divide-y divide-border">
							{#if filteredItems.length === 0}
								<tr>
									<td colspan="5" class="px-3 py-3 text-center text-text-muted">No matching references.</td>
								</tr>
							{:else}
								{#each filteredItems as item, idx (`${item.sourceType}:${item.sourceId}:${item.relationType}:${item.fieldPath}:${item.isDraft}:${item.federated ? 'f' : 'd'}:${idx}`)}
									{@const safeHref = sanitizeAdminHref(item.adminUrl || item.editorUrl)}
									<tr class="hover:bg-surface-muted/40">
										<td class="px-3 py-2">
											<Badge status="info" outline={true}>
												{item.sourceType.replace(/_/g, ' ')}
											</Badge>
										</td>
										<td class="px-3 py-2 font-medium">
											{item.sourceLabel}
											{#if item.sourceSiteName}
												<span class="ml-1 text-text-muted">({item.sourceSiteName})</span>
											{/if}
										</td>
										<td class="px-3 py-2 text-text-muted">
											{item.relationType}
											{#if item.fieldPath}
												<span class="ml-1 font-mono text-[11px]">{item.fieldPath}</span>
											{/if}
										</td>
										<td class="px-3 py-2">
											<Badge status={item.isDraft ? 'warning' : 'success'}>
												{item.isDraft ? 'Draft' : 'Live'}
											</Badge>
										</td>
										<td class="px-3 py-2 text-right">
											{#if safeHref}
												<a href={safeHref} class="text-accent hover:underline" onclick={onClose}>
													Open
												</a>
											{:else}
												<span class="text-text-muted">—</span>
											{/if}
										</td>
									</tr>
								{/each}
							{/if}
						</tbody>
					</table>
				</div>
				{#if report.totalCount > report.items.length}
					<div class="text-xs text-text-muted">
						Showing {report.items.length} of {report.totalCount} reference(s).
					</div>
				{/if}
			{/if}

			{#if !isInspect && detachOption && report.totalCount > 0}
				<label class="flex items-start gap-2 rounded-md border border-border bg-surface p-2.5 text-xs">
					<input type="checkbox" bind:checked={useDetach} class="mt-0.5" />
					<span>Detach synced component usages (inline copies) before deleting.</span>
				</label>
			{/if}

			{#if !isInspect && needsForceAcknowledgement}
				<label class="flex items-start gap-2 rounded-md border border-danger/40 bg-danger-subtle/40 p-2.5 text-xs">
					<input type="checkbox" bind:checked={confirmedForce} class="mt-0.5" />
					<span>
						{#if report.blocking}
							I understand this will affect <strong>{report.liveCount}</strong> live reference(s) and want to proceed anyway.
						{:else}
							I understand the impact of this action and want to proceed anyway.
						{/if}
					</span>
				</label>
			{/if}
		{/if}

		<div class="flex items-center justify-end gap-2 border-t border-border pt-3">
			<Button variant="secondary" disabled={submitting} onclick={onClose}>{isInspect ? 'Close' : 'Cancel'}</Button>
			{#if !isInspect}
				<Button
					variant={action === 'delete' ? 'danger' : 'primary'}
					disabled={!canSubmit}
					onclick={handleConfirm}
				>
					{submitting ? 'Working…' : resolvedConfirmLabel}
				</Button>
			{/if}
		</div>
	</div>
</ModalDialog>
