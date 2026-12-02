<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import { toLocalDateTimeInput, fromLocalDateTimeInput, formatLocalDateTime } from '$lib/publishingDate';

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
	let activeTab = $state<'scheduled' | 'policies'>('scheduled');
	let sites = $state<SiteOption[]>([]);
	let selectedSiteId = $state('');
	let scheduledItems = $state<ScheduledItem[]>([]);
	let policies = $state<PolicyRow[]>([]);
	let workflows = $state<WorkflowOption[]>([]);
	let loading = $state(true);
	let busy = $state(false);
	let error = $state('');
	let message = $state('');

	// Queue filters
	let filterObjectType = $state('');
	let filterStatus = $state('');
	let filterHalted = $state(false);
	let filterSearch = $state('');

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
		const params = new URLSearchParams();
		if (selectedSiteId) params.set('siteId', selectedSiteId);
		if (filterObjectType) params.set('objectType', filterObjectType);
		if (filterStatus) params.set('status', filterStatus);
		if (filterHalted) params.set('halted', '1');
		if (filterSearch.trim()) params.set('search', filterSearch.trim());
		const q = params.toString() ? `?${params.toString()}` : '';
		const response = await api.request(`/content/publishing/scheduled${q}`);
		scheduledItems = response.items ?? [];
		const validKeys = new Set(scheduledItems.map(itemKey));
		selectedKeys = selectedKeys.filter((k) => validKeys.has(k));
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
			await Promise.all([loadScheduled(), loadPolicies()]);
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
			<select bind:value={selectedSiteId} onchange={refreshAll}>
				{#each sites as site (site.id)}
					<option value={String(site.id)}>{site.name} ({site.domain})</option>
				{/each}
			</select>
		</label>
	</div>

	{#if error}<div class="alert error" role="alert">{error}</div>{/if}
	{#if message}<div class="alert success">{message}</div>{/if}

	<div class="tabs" role="tablist">
		<button type="button" role="tab" aria-selected={activeTab === 'scheduled'} class:active={activeTab === 'scheduled'} onclick={() => (activeTab = 'scheduled')}>
			Scheduled queue ({scheduledItems.length})
		</button>
		<button type="button" role="tab" aria-selected={activeTab === 'policies'} class:active={activeTab === 'policies'} onclick={() => (activeTab = 'policies')}>
			Object-type policies ({policies.length})
		</button>
	</div>

	{#if loading}
		<p>Loading…</p>
	{:else if activeTab === 'scheduled'}
		<div class="filter-bar">
			<select bind:value={filterObjectType} onchange={loadScheduled} aria-label="Filter by object type">
				<option value="">All types</option>
				<option value="page">Page</option>
				<option value="customcontententry">Custom Content Entry</option>
				<option value="digital_asset">Digital Asset</option>
				<option value="template">Template</option>
				<option value="shell">Shell</option>
				<option value="lexeme">Lexeme</option>
				<option value="site_home">Site Home</option>
			</select>
			<select bind:value={filterStatus} onchange={loadScheduled} aria-label="Filter by state">
				<option value="">Active &amp; Scheduled</option>
				<option value="scheduled">Scheduled</option>
				<option value="pending_unpublish">Published (pending unpublish)</option>
				<option value="in_review">In Review</option>
				<option value="approved">Approved</option>
			</select>
			<label class="checkbox">
				<input type="checkbox" bind:checked={filterHalted} onchange={loadScheduled} />
				Halted only
			</label>
			<input type="search" bind:value={filterSearch} placeholder="Search title or ID…" onkeydown={(e) => e.key === 'Enter' && loadScheduled()} />
			<button type="button" onclick={loadScheduled} disabled={busy}>Refresh</button>
		</div>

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
			<table class="data-table">
				<thead>
					<tr>
						<th><input type="checkbox" checked={allSelected} onchange={toggleSelectAll} aria-label="Select all" /></th>
						<th>Target</th>
						<th>State</th>
						<th>Publish At</th>
						<th>Unpublish At</th>
						<th>Attempts / Status</th>
						<th>Actions</th>
					</tr>
				</thead>
				<tbody>
					{#each scheduledItems as item (itemKey(item))}
						<tr>
							<td><input type="checkbox" checked={selectedKeys.includes(itemKey(item))} onchange={() => toggleSelectItem(item)} aria-label="Select item" /></td>
							<td>
								<strong>{item.title || `${item.objectType}#${item.objectId}`}</strong>
								<div class="meta">{item.objectType} #{item.objectId}</div>
							</td>
							<td>
								<span class="badge">{item.lifecycleState}</span>
								{#if item.isHalted}
									<span class="badge badge-danger">Halted</span>
								{/if}
							</td>
							<td>{formatLocalDateTime(item.publishAt)}</td>
							<td>{formatLocalDateTime(item.unpublishAt)}</td>
							<td>
								{item.scheduleAttempts}
								{#if item.scheduleLastError}
									<div class="error-text">{item.scheduleLastError}</div>
								{/if}
								{#if item.scheduleNextRetryAt && !item.isHalted}
									<div class="meta">Next retry: {formatLocalDateTime(item.scheduleNextRetryAt)}</div>
								{/if}
							</td>
							<td class="actions">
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
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		{/if}
	{:else}
		<table class="data-table">
			<thead>
				<tr>
					<th>Object Type</th>
					<th>Source</th>
					<th>Default Workflow</th>
					<th>Editor Selection</th>
					<th>Actions</th>
				</tr>
			</thead>
			<tbody>
				{#each policies as row (row.objectType)}
					<tr>
						<td>
							<strong>{row.label}</strong>
							<div class="meta">{row.objectType}</div>
						</td>
						<td><span class="badge">{row.source}</span></td>
						<td>
							<select bind:value={row.defaultDefinitionId}>
								{#each workflows as wf (wf.id)}
									<option value={wf.id}>{wf.name} ({wf.key})</option>
								{/each}
							</select>
						</td>
						<td>
							<label class="checkbox">
								<input type="checkbox" bind:checked={row.allowEditorSelection} />
								Allow editors to switch
							</label>
						</td>
						<td class="actions">
							<button type="button" class="primary" onclick={() => savePolicy(row)}>Save</button>
							{#if row.source === 'site'}
								<button type="button" onclick={() => resetPolicy(row)}>Reset</button>
							{/if}
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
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
