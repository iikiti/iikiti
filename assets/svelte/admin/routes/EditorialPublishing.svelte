<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import { toLocalDateTimeInput, fromLocalDateTimeInput, formatLocalDateTime } from '$lib/publishingDate';
	import CalendarView from './editorial/CalendarView.svelte';
	import PlanningBoard from './editorial/PlanningBoard.svelte';
	import EditorialFilters from './editorial/EditorialFilters.svelte';
	import {
		type BoardColumnKey,
		type CalendarMode,
		getRangeForView,
		resolveBoardDropTransition,
	} from './editorial/calendarMath';

	interface Props {
		api: ApiClient;
		debug?: boolean;
	}

	interface SiteOption {
		id: string | number;
		name: string;
		domain: string;
	}

	interface ScheduledItem {
		objectType: string;
		objectId: number;
		siteId: number;
		title: string | null;
		lifecycleState: string;
		isLive: boolean;
		supportsUnpublish: boolean;
		publishAt: string | null;
		unpublishAt: string | null;
		scheduleAttempts: number;
		scheduleLastError: string | null;
		scheduleNextRetryAt: string | null;
		isHalted: boolean;
		editorUrl: string | null;
		locale?: string | null;
		contentTypeSlug?: string | null;
		releaseIds?: number[];
	}

	interface PolicyRow {
		objectType: string;
		label: string;
		source: 'site' | 'global' | 'type_default';
		defaultDefinitionId: number | null;
		defaultDefinitionKey: string | null;
		allowedDefinitionIds: number[];
		allowEditorSelection: boolean;
	}

	interface WorkflowOption {
		id: number;
		key: string;
		name: string;
	}

	let { api }: Props = $props();
	let activeTab = $state<'scheduled' | 'calendar' | 'board' | 'policies'>('scheduled');
	let sites = $state<SiteOption[]>([]);
	let selectedSiteId = $state('');
	let scheduledItems = $state<ScheduledItem[]>([]);
	let policies = $state<PolicyRow[]>([]);
	let workflows = $state<WorkflowOption[]>([]);
	let contentTypes = $state<Array<{ slug: string; label: string }>>([]);
	let releases = $state<Array<{ id: number; name: string; status: string }>>([]);
	let calendarMode = $state<CalendarMode>('month');
	let calendarAnchor = $state<Date>(new Date());
	let loading = $state(true);
	let busy = $state(false);
	let error = $state('');
	let message = $state('');

	// Queue / Calendar / Board shared filters
	let filterObjectType = $state('');
	let filterContentType = $state('');
	let filterLocale = $state('');
	let filterReleaseId = $state('');
	let filterStatus = $state('');
	let filterHalted = $state(false);
	let filterSearch = $state('');
	let scheduledLoadSeq = 0;

	// Selection & reschedule modal
	let selectedKeys = $state<string[]>([]);
	let rescheduleTargets = $state<ScheduledItem[]>([]);
	let modalPublishAt = $state('');
	let modalUnpublishAt = $state('');

	const itemKey = (item: ScheduledItem): string => `${item.objectType}:${item.objectId}`;
	const isSafeEditorUrl = (url: string | null): url is string =>
		typeof url === 'string' && /^\/(?![/\\])/.test(url);
	const showModalUnpublish = $derived(
		rescheduleTargets.length !== 1 || rescheduleTargets[0].supportsUnpublish !== false,
	);
	const allSelected = $derived(
		scheduledItems.length > 0 && scheduledItems.every((item) => selectedKeys.includes(itemKey(item))),
	);
	const selectedItems = $derived(
		scheduledItems.filter((item) => selectedKeys.includes(itemKey(item))),
	);

	async function loadSites(): Promise<void> {
		const response = await api.request('/admin/workflows/sites');
		sites = response.sites ?? [];
		if ('' === selectedSiteId) {
			selectedSiteId = String(response.defaultSiteId ?? sites[0]?.id ?? '');
		}
	}

	async function loadScheduled(): Promise<void> {
		const seq = ++scheduledLoadSeq;
		const params = new URLSearchParams();
		if (selectedSiteId) params.set('siteId', selectedSiteId);
		if (filterObjectType) params.set('objectType', filterObjectType);
		if (filterContentType) params.set('contentType', filterContentType);
		if (filterLocale.trim()) params.set('locale', filterLocale.trim());
		if (filterReleaseId) params.set('releaseId', filterReleaseId);
		if (activeTab === 'scheduled' && filterStatus) params.set('status', filterStatus);
		if (filterHalted) params.set('halted', '1');
		if (filterSearch.trim()) params.set('search', filterSearch.trim());
		if (activeTab === 'calendar') {
			const range = getRangeForView(calendarMode, calendarAnchor);
			params.set('from', range.from);
			params.set('to', range.to);
		}
		const q = params.toString() ? `?${params.toString()}` : '';
		try {
			const response = await api.request(`/content/publishing/scheduled${q}`);
			if (seq !== scheduledLoadSeq) return;
			error = '';
			scheduledItems = response.items ?? [];
			const validKeys = new Set(scheduledItems.map(itemKey));
			selectedKeys = selectedKeys.filter((k) => validKeys.has(k));
		} catch (e) {
			if (seq !== scheduledLoadSeq) return;
			error = e instanceof Error ? e.message : 'Failed to load scheduled items.';
		}
	}

	async function loadFilterOptions(): Promise<void> {
		const siteQs = selectedSiteId ? `&siteId=${encodeURIComponent(selectedSiteId)}` : '';
		try {
			const ctRes = await api.request(`/admin/content-types${selectedSiteId ? `?siteId=${encodeURIComponent(selectedSiteId)}` : ''}`);
			contentTypes = Array.isArray(ctRes?.items)
				? ctRes.items.map((c: any) => ({ slug: String(c.slug ?? ''), label: String(c.label ?? c.slug ?? '') })).filter((c: any) => c.slug)
				: [];
		} catch {
			contentTypes = [];
		}
		try {
			const relRes = await api.request(`/content/releases?limit=100${siteQs}`);
			releases = Array.isArray(relRes?.items)
				? relRes.items.map((r: any) => ({ id: Number(r.id), name: String(r.name ?? `Release #${r.id}`), status: String(r.status ?? '') }))
				: [];
		} catch {
			releases = [];
		}
	}

	async function handleCalendarRescheduleDrop(
		item: ScheduledItem,
		kind: 'publish' | 'unpublish',
		newIso: string,
	): Promise<void> {
		if (busy) return;
		busy = true;
		error = '';
		message = '';
		try {
			const payload =
				kind === 'publish'
					? { publishAt: newIso, unpublishAt: item.unpublishAt }
					: { publishAt: item.isLive ? null : item.publishAt, unpublishAt: newIso };
			await api.request(`/content/publishing/${encodeURIComponent(item.objectType)}/${item.objectId}/schedule`, {
				method: 'POST',
				body: JSON.stringify(payload),
			});
			message = `Rescheduled ${kind} for ${item.title || `${item.objectType}#${item.objectId}`}.`;
			await loadScheduled();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to reschedule item.';
		} finally {
			busy = false;
		}
	}

	async function handleBoardColumnDrop(
		item: ScheduledItem,
		fromCol: BoardColumnKey,
		toCol: BoardColumnKey,
	): Promise<void> {
		const action = resolveBoardDropTransition(fromCol, toCol);
		if (!action) {
			error = `Moving directly from "${fromCol}" to "${toCol}" is not supported.`;
			return;
		}
		if (action === '__schedule_modal__') {
			openRescheduleModal([item]);
			return;
		}
		if (busy) return;
		busy = true;
		error = '';
		message = '';
		try {
			const statusRes = await api.request(`/content/publishing/${encodeURIComponent(item.objectType)}/${item.objectId}`);
			const enabled: string[] = Array.isArray(statusRes?.enabledTransitions) ? statusRes.enabledTransitions : [];
			if (!enabled.includes(action)) {
				error = `Transition "${action}" is not currently allowed for ${item.title || `${item.objectType}#${item.objectId}`}.`;
				return;
			}
			await api.request(`/content/publishing/${encodeURIComponent(item.objectType)}/${item.objectId}/transitions/${encodeURIComponent(action)}`, {
				method: 'POST',
				body: JSON.stringify({}),
			});
			message = `Applied "${action}" to ${item.title || `${item.objectType}#${item.objectId}`}.`;
			await loadScheduled();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Transition failed.';
		} finally {
			busy = false;
		}
	}

	async function switchTab(next: 'scheduled' | 'calendar' | 'board' | 'policies'): Promise<void> {
		activeTab = next;
		if (next !== 'policies') {
			await loadScheduled();
		}
	}

	async function loadPolicies(): Promise<void> {
		if (!selectedSiteId) {
			policies = [];
			return;
		}
		const response = await api.request(`/admin/workflows/content-policies?siteId=${encodeURIComponent(selectedSiteId)}`);
		policies = response.policies ?? [];
		workflows = response.workflows ?? [];
	}

	async function refreshAll(): Promise<void> {
		loading = true;
		error = '';
		try {
			await Promise.all([loadScheduled(), loadPolicies(), loadFilterOptions()]);
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load editorial publishing data.';
		} finally {
			loading = false;
		}
	}

	onMount(async () => {
		try {
			await loadSites();
			await refreshAll();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load editorial publishing.';
			loading = false;
		}
	});

	function toggleSelectAll(): void {
		selectedKeys = allSelected ? [] : scheduledItems.map(itemKey);
	}

	function toggleSelectItem(item: ScheduledItem): void {
		const key = itemKey(item);
		if (selectedKeys.includes(key)) {
			selectedKeys = selectedKeys.filter((k) => k !== key);
		} else {
			selectedKeys = [...selectedKeys, key];
		}
	}

	function openRescheduleModal(items: ScheduledItem[]): void {
		rescheduleTargets = items;
		const first = items[0];
		modalPublishAt = items.length === 1 ? toLocalDateTimeInput(first?.publishAt) : '';
		modalUnpublishAt = items.length === 1 ? toLocalDateTimeInput(first?.unpublishAt) : '';
	}

	function closeRescheduleModal(): void {
		rescheduleTargets = [];
		modalPublishAt = '';
		modalUnpublishAt = '';
	}

	async function submitReschedule(event: Event): Promise<void> {
		event.preventDefault();
		if (rescheduleTargets.length === 0 || busy) return;
		const publishAt = fromLocalDateTimeInput(modalPublishAt);
		const unpublishAt = fromLocalDateTimeInput(modalUnpublishAt);
		if (!publishAt && !unpublishAt) {
			error = 'Please enter at least one publish or unpublish timestamp.';
			return;
		}

		busy = true;
		error = '';
		message = '';
		try {
			if (rescheduleTargets.length === 1) {
				const item = rescheduleTargets[0];
				await api.request(`/content/publishing/${encodeURIComponent(item.objectType)}/${item.objectId}/schedule`, {
					method: 'POST',
					body: JSON.stringify({ publishAt, unpublishAt }),
				});
				message = `Updated schedule for ${item.title || `${item.objectType}#${item.objectId}`}.`;
			} else {
				const res = await api.request('/content/publishing/bulk/schedule', {
					method: 'POST',
					body: JSON.stringify({
						items: rescheduleTargets.map((i) => ({ objectType: i.objectType, objectId: i.objectId })),
						publishAt,
						unpublishAt,
					}),
				});
				const summary = res.summary ?? { succeeded: 0, failed: 0 };
				message = `Bulk schedule completed: ${summary.succeeded} succeeded, ${summary.failed} failed.`;
				if ((res.failed ?? []).length > 0) {
					error = (res.failed as Array<{ objectType: string; objectId: number; error: string }>)
						.map((f) => `${f.objectType}#${f.objectId}: ${f.error}`)
						.join('; ');
				}
			}
			closeRescheduleModal();
			await loadScheduled();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to update schedule.';
		} finally {
			busy = false;
		}
	}

	async function cancelSchedule(item: ScheduledItem, target: 'all' | 'unpublish' = 'all'): Promise<void> {
		error = '';
		message = '';
		busy = true;
		try {
			const q = target !== 'all' ? `?target=${encodeURIComponent(target)}` : '';
			await api.request(`/content/publishing/${encodeURIComponent(item.objectType)}/${item.objectId}/schedule${q}`, {
				method: 'DELETE',
			});
			message = `Cancelled schedule for ${item.title || `${item.objectType}#${item.objectId}`}.`;
			await loadScheduled();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Could not cancel schedule.';
		} finally {
			busy = false;
		}
	}

	async function retryItem(item: ScheduledItem): Promise<void> {
		error = '';
		message = '';
		busy = true;
		try {
			const res = await api.request(`/content/publishing/${encodeURIComponent(item.objectType)}/${item.objectId}/schedule/retry`, {
				method: 'POST',
				body: JSON.stringify({ runNow: true }),
			});
			if (res?.scheduleLastError) {
				error = `Retry failed: ${String(res.scheduleLastError)}`;
			} else {
				message = `Retried schedule for ${item.title || `${item.objectType}#${item.objectId}`}.`;
			}
			await loadScheduled();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Retry failed.';
		} finally {
			busy = false;
		}
	}

	async function bulkCancel(): Promise<void> {
		if (selectedItems.length === 0 || busy) return;
		error = '';
		message = '';
		busy = true;
		try {
			const res = await api.request('/content/publishing/bulk/cancel-schedule', {
				method: 'POST',
				body: JSON.stringify({
					items: selectedItems.map((i) => ({ objectType: i.objectType, objectId: i.objectId })),
					target: 'all',
				}),
			});
			const summary = res.summary ?? { succeeded: 0, failed: 0 };
			message = `Bulk cancel completed: ${summary.succeeded} succeeded, ${summary.failed} failed.`;
			if ((res.failed ?? []).length > 0) {
				error = (res.failed as Array<{ objectType: string; objectId: number; error: string }>)
					.map((f) => `${f.objectType}#${f.objectId}: ${f.error}`)
					.join('; ');
			}
			selectedKeys = [];
			await loadScheduled();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Bulk cancel failed.';
		} finally {
			busy = false;
		}
	}

	async function savePolicy(row: PolicyRow): Promise<void> {
		if (!selectedSiteId || !row.defaultDefinitionId) return;
		error = '';
		message = '';
		try {
			await api.request(`/admin/workflows/content-policies/${encodeURIComponent(row.objectType)}`, {
				method: 'PUT',
				body: JSON.stringify({
					siteId: Number(selectedSiteId),
					defaultDefinitionId: Number(row.defaultDefinitionId),
					allowedDefinitionIds: row.allowedDefinitionIds.length > 0 ? row.allowedDefinitionIds : [Number(row.defaultDefinitionId)],
					allowEditorSelection: row.allowEditorSelection,
				}),
			});
			message = `Saved workflow policy for "${row.objectType}".`;
			await loadPolicies();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to save policy.';
		}
	}

	async function resetPolicy(row: PolicyRow): Promise<void> {
		if (!selectedSiteId) return;
		error = '';
		message = '';
		try {
			await api.request(`/admin/workflows/content-policies/${encodeURIComponent(row.objectType)}?siteId=${encodeURIComponent(selectedSiteId)}`, {
				method: 'DELETE',
			});
			message = `Reset site override for "${row.objectType}".`;
			await loadPolicies();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to reset policy.';
		}
	}
</script>

<div class="editorial-publishing">
	<div class="page-header">
		<div>
			<h1>Editorial Publishing &amp; Workflow Policies</h1>
			<p class="subtitle">Monitor scheduled publishes/unpublishes and configure default editorial workflows per object type.</p>
		</div>
		<label class="site-picker">
			<span>Site</span>
			<select bind:value={selectedSiteId} onchange={() => { filterReleaseId = ''; void refreshAll(); }}>
				{#each sites as site (site.id)}
					<option value={String(site.id)}>{site.name} ({site.domain})</option>
				{/each}
			</select>
		</label>
	</div>

	{#if error}<div class="alert error" role="alert">{error}</div>{/if}
	{#if message}<div class="alert success">{message}</div>{/if}

	<div class="tabs" role="tablist">
		<button type="button" role="tab" aria-selected={activeTab === 'scheduled'} class:active={activeTab === 'scheduled'} onclick={() => void switchTab('scheduled')}>
			Scheduled queue ({scheduledItems.length})
		</button>
		<button type="button" role="tab" aria-selected={activeTab === 'calendar'} class:active={activeTab === 'calendar'} onclick={() => void switchTab('calendar')}>
			Calendar
		</button>
		<button type="button" role="tab" aria-selected={activeTab === 'board'} class:active={activeTab === 'board'} onclick={() => void switchTab('board')}>
			Planning board
		</button>
		<button type="button" role="tab" aria-selected={activeTab === 'policies'} class:active={activeTab === 'policies'} onclick={() => void switchTab('policies')}>
			Object-type policies ({policies.length})
		</button>
	</div>

	{#if loading}
		<p>Loading…</p>
	{:else if activeTab === 'calendar'}
		<EditorialFilters
			bind:filterObjectType
			bind:filterContentType
			bind:filterLocale
			bind:filterReleaseId
			bind:filterStatus
			bind:filterHalted
			bind:filterSearch
			showStatusFilter={false}
			{contentTypes}
			{releases}
			onChange={() => void loadScheduled()}
		/>
		<CalendarView
			items={scheduledItems}
			mode={calendarMode}
			anchorDate={calendarAnchor}
			{busy}
			onNavigate={(next) => { calendarAnchor = next; void loadScheduled(); }}
			onModeChange={(next) => { calendarMode = next; void loadScheduled(); }}
			onRescheduleDrop={(item, kind, newIso) => void handleCalendarRescheduleDrop(item, kind, newIso)}
			onOpenReschedule={(item) => openRescheduleModal([item])}
		/>
	{:else if activeTab === 'board'}
		<EditorialFilters
			bind:filterObjectType
			bind:filterContentType
			bind:filterLocale
			bind:filterReleaseId
			bind:filterStatus
			bind:filterHalted
			bind:filterSearch
			showStatusFilter={false}
			{contentTypes}
			{releases}
			onChange={() => void loadScheduled()}
		/>
		<PlanningBoard
			items={scheduledItems}
			{busy}
			onColumnDrop={(item, fromCol, toCol) => void handleBoardColumnDrop(item, fromCol, toCol)}
			onOpenReschedule={(item) => openRescheduleModal([item])}
			onRetry={(item) => void retryItem(item)}
			onCancelSchedule={(item) => void cancelSchedule(item, 'all')}
		/>
	{:else if activeTab === 'scheduled'}
		<EditorialFilters
			bind:filterObjectType
			bind:filterContentType
			bind:filterLocale
			bind:filterReleaseId
			bind:filterStatus
			bind:filterHalted
			bind:filterSearch
			showStatusFilter={true}
			{contentTypes}
			{releases}
			onChange={() => void loadScheduled()}
		/>

		{#if selectedItems.length > 0}
			<div class="bulk-bar">
				<span>{selectedItems.length} selected</span>
				<button type="button" class="primary" onclick={() => openRescheduleModal(selectedItems)} disabled={busy}>Bulk reschedule</button>
				<button type="button" onclick={bulkCancel} disabled={busy}>Bulk cancel</button>
			</div>
		{/if}

		{#if scheduledItems.length === 0}
			<p class="empty">No items match the current scheduled publishing filters.</p>
		{:else}
			{#snippet selectAllHeader()}
				<input type="checkbox" checked={allSelected} onchange={toggleSelectAll} aria-label="Select all" />
			{/snippet}

			{#snippet selectItemCell(item: ScheduledItem)}
				<input type="checkbox" checked={selectedKeys.includes(itemKey(item))} onchange={() => toggleSelectItem(item)} aria-label="Select item" />
			{/snippet}

			{#snippet targetCell(item: ScheduledItem)}
				<strong>{item.title || `${item.objectType}#${item.objectId}`}</strong>
				<div class="meta">{item.objectType} #{item.objectId}</div>
			{/snippet}

			{#snippet stateCell(item: ScheduledItem)}
				<span class="badge">{item.lifecycleState}</span>
				{#if item.isHalted}
					<span class="badge badge-danger">Halted</span>
				{/if}
			{/snippet}

			{#snippet attemptsCell(item: ScheduledItem)}
				{item.scheduleAttempts}
				{#if item.scheduleLastError}
					<div class="error-text">{item.scheduleLastError}</div>
				{/if}
				{#if item.scheduleNextRetryAt && !item.isHalted}
					<div class="meta">Next retry: {formatLocalDateTime(item.scheduleNextRetryAt)}</div>
				{/if}
			{/snippet}

			{#snippet scheduledActionsCell(item: ScheduledItem)}
				<div class="actions">
					{#if isSafeEditorUrl(item.editorUrl)}
						<a href={item.editorUrl} target="_blank" rel="noopener noreferrer">Open</a>
					{/if}
					<button type="button" onclick={() => openRescheduleModal([item])} disabled={busy}>Reschedule</button>
					{#if item.scheduleAttempts > 0 || item.scheduleLastError}
						<button type="button" class="primary" onclick={() => retryItem(item)} disabled={busy}>Retry</button>
					{/if}
					{#if item.publishAt}
						<button type="button" onclick={() => cancelSchedule(item, 'all')} disabled={busy}>Cancel</button>
					{:else if item.unpublishAt}
						<button type="button" onclick={() => cancelSchedule(item, 'unpublish')} disabled={busy}>Clear unpublish</button>
					{/if}
				</div>
			{/snippet}

			{@const scheduledColumns: DataTableColumn<ScheduledItem>[] = [
				{ key: 'select', label: '', sortable: false, header: selectAllHeader, cell: selectItemCell },
				{
					key: 'title',
					label: 'Target',
					sortValue: (row) => row.title || `${row.objectType}#${row.objectId}`,
					cell: targetCell,
				},
				{ key: 'lifecycleState', label: 'State', cell: stateCell },
				{ key: 'publishAt', label: 'Publish At', render: (v) => formatLocalDateTime(v) },
				{ key: 'unpublishAt', label: 'Unpublish At', render: (v) => formatLocalDateTime(v) },
				{ key: 'scheduleAttempts', label: 'Attempts / Status', cell: attemptsCell },
				{ key: 'actions', label: 'Actions', sortable: false, cell: scheduledActionsCell },
			]}

			<DataTable
				data={scheduledItems}
				columns={scheduledColumns}
				rowKey={(row) => itemKey(row)}
				emptyMessage="No items match the current scheduled publishing filters."
			/>
		{/if}
	{:else}
		{#snippet policyTypeCell(row: PolicyRow)}
			<strong>{row.label}</strong>
			<div class="meta">{row.objectType}</div>
		{/snippet}

		{#snippet policySourceCell(row: PolicyRow)}
			<span class="badge">{row.source}</span>
		{/snippet}

		{#snippet policyWorkflowCell(row: PolicyRow)}
			<select bind:value={row.defaultDefinitionId}>
				{#each workflows as wf (wf.id)}
					<option value={wf.id}>{wf.name} ({wf.key})</option>
				{/each}
			</select>
		{/snippet}

		{#snippet policySelectionCell(row: PolicyRow)}
			<label class="checkbox">
				<input type="checkbox" bind:checked={row.allowEditorSelection} />
				Allow editors to switch
			</label>
		{/snippet}

		{#snippet policyActionsCell(row: PolicyRow)}
			<div class="actions">
				<button type="button" class="primary" onclick={() => savePolicy(row)}>Save</button>
				{#if row.source === 'site'}
					<button type="button" onclick={() => resetPolicy(row)}>Reset</button>
				{/if}
			</div>
		{/snippet}

		{@const policyColumns: DataTableColumn<PolicyRow>[] = [
			{ key: 'label', label: 'Object Type', cell: policyTypeCell },
			{ key: 'source', label: 'Source', cell: policySourceCell },
			{ key: 'defaultDefinitionKey', label: 'Default Workflow', cell: policyWorkflowCell },
			{ key: 'allowEditorSelection', label: 'Editor Selection', cell: policySelectionCell },
			{ key: 'actions', label: 'Actions', sortable: false, cell: policyActionsCell },
		]}

		<DataTable
			data={policies}
			columns={policyColumns}
			rowKey={(row) => row.objectType}
			emptyMessage="No object-type policies configured."
		/>
	{/if}

	{#if rescheduleTargets.length > 0}
		<div class="modal-backdrop" role="dialog" aria-modal="true">
			<form class="modal" onsubmit={submitReschedule}>
				<h2>{rescheduleTargets.length === 1 ? 'Reschedule item' : `Bulk reschedule (${rescheduleTargets.length} items)`}</h2>
				<label>
					<span>Publish at</span>
					<input type="datetime-local" bind:value={modalPublishAt} />
				</label>
				{#if showModalUnpublish}
					<label>
						<span>Unpublish at (optional)</span>
						<input type="datetime-local" bind:value={modalUnpublishAt} />
					</label>
				{/if}
				<div class="actions">
					<button type="submit" class="primary" disabled={busy}>Save schedule</button>
					<button type="button" onclick={closeRescheduleModal} disabled={busy}>Close</button>
				</div>
			</form>
		</div>
	{/if}
</div>

<style>
	.editorial-publishing { display: flex; flex-direction: column; gap: 16px; }
	.page-header { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; flex-wrap: wrap; }
	.subtitle { margin: 4px 0 0; opacity: 0.75; }
	.site-picker { display: flex; flex-direction: column; gap: 4px; font-size: 0.9rem; }
	.tabs { display: flex; gap: 8px; border-bottom: 1px solid var(--ik-border, #e5e7eb); padding-bottom: 8px; }
	.tabs button { padding: 6px 12px; border: 1px solid transparent; background: transparent; border-radius: 6px; cursor: pointer; font-weight: 600; }
	.tabs button.active { background: var(--ik-accent, #945231); color: #fff; }
	.filter-bar, .bulk-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
	.bulk-bar { padding: 8px 12px; border-radius: 6px; background: #f3f4f6; }
	.filter-bar input, .filter-bar select, .filter-bar button, .bulk-bar button { padding: 6px 10px; border-radius: 6px; border: 1px solid #d1d5db; }
	.data-table { width: 100%; border-collapse: collapse; }
	.data-table th, .data-table td { text-align: left; padding: 10px 8px; border-bottom: 1px solid var(--ik-border, #e5e7eb); }
	.meta { font-size: 0.8rem; opacity: 0.7; }
	.badge { padding: 2px 8px; border-radius: 999px; font-size: 0.78rem; background: #e5e7eb; color: #1f2937; }
	.badge-danger { background: #fee2e2; color: #991b1b; }
	.actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
	.actions button, .bulk-bar button.primary { padding: 5px 10px; border-radius: 6px; border: 1px solid #d1d5db; cursor: pointer; }
	.actions button.primary, .bulk-bar button.primary { background: var(--ik-accent, #945231); color: #fff; border-color: transparent; }
	.alert { padding: 10px 12px; border-radius: 6px; }
	.alert.error { background: #fee2e2; color: #991b1b; }
	.alert.success { background: #dcfce7; color: #166534; }
	.error-text { color: #b91c1c; font-size: 0.8rem; }
	.modal-backdrop { position: fixed; inset: 0; background: rgba(0, 0, 0, 0.45); display: flex; align-items: center; justify-content: center; z-index: 1000; }
	.modal { background: #fff; padding: 20px; border-radius: 8px; min-width: 320px; display: flex; flex-direction: column; gap: 12px; }
	.modal label { display: flex; flex-direction: column; gap: 4px; font-size: 0.85rem; }
	.modal input { padding: 6px 8px; border-radius: 6px; border: 1px solid #d1d5db; }
</style>
