<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';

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
		publishAt: string | null;
		unpublishAt: string | null;
		scheduleAttempts: number;
		scheduleLastError: string | null;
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
	let error = $state('');
	let message = $state('');

	async function loadSites(): Promise<void> {
		const response = await api.request('/admin/workflows/sites');
		sites = response.sites ?? [];
		if ('' === selectedSiteId) {
			selectedSiteId = String(response.defaultSiteId ?? sites[0]?.id ?? '');
		}
	}

	async function loadScheduled(): Promise<void> {
		const q = selectedSiteId ? `?siteId=${encodeURIComponent(selectedSiteId)}` : '';
		const response = await api.request(`/content/publishing/scheduled${q}`);
		scheduledItems = response.items ?? [];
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

	async function cancelSchedule(item: ScheduledItem): Promise<void> {
		error = '';
		message = '';
		try {
			await api.request(`/content/publishing/${encodeURIComponent(item.objectType)}/${item.objectId}/schedule`, {
				method: 'DELETE',
			});
			message = `Cancelled schedule for ${item.objectType}#${item.objectId}.`;
			await loadScheduled();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Could not cancel schedule.';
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
		{#if scheduledItems.length === 0}
			<p class="empty">No items currently have a scheduled publish or unpublish timestamp.</p>
		{:else}
			<table class="data-table">
				<thead>
					<tr>
						<th>Target</th>
						<th>State</th>
						<th>Publish At</th>
						<th>Unpublish At</th>
						<th>Attempts</th>
						<th>Actions</th>
					</tr>
				</thead>
				<tbody>
					{#each scheduledItems as item (`${item.objectType}:${item.objectId}`)}
						<tr>
							<td>
								<strong>{item.title || `${item.objectType}#${item.objectId}`}</strong>
								<div class="meta">{item.objectType} #{item.objectId}</div>
							</td>
							<td><span class="badge">{item.lifecycleState}</span></td>
							<td>{item.publishAt ? new Date(item.publishAt).toLocaleString() : '—'}</td>
							<td>{item.unpublishAt ? new Date(item.unpublishAt).toLocaleString() : '—'}</td>
							<td>
								{item.scheduleAttempts}
								{#if item.scheduleLastError}
									<div class="error-text">{item.scheduleLastError}</div>
								{/if}
							</td>
							<td class="actions">
								{#if item.editorUrl}
									<a href={item.editorUrl} target="_blank" rel="noreferrer">Open in editor</a>
								{/if}
								<button type="button" onclick={() => cancelSchedule(item)}>Cancel schedule</button>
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
</div>

<style>
	.editorial-publishing { display: flex; flex-direction: column; gap: 16px; }
	.page-header { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; flex-wrap: wrap; }
	.subtitle { margin: 4px 0 0; opacity: 0.75; }
	.site-picker { display: flex; flex-direction: column; gap: 4px; font-size: 0.9rem; }
	.tabs { display: flex; gap: 8px; border-bottom: 1px solid var(--ik-border, #e5e7eb); padding-bottom: 8px; }
	.tabs button { padding: 6px 12px; border: 1px solid transparent; background: transparent; border-radius: 6px; cursor: pointer; font-weight: 600; }
	.tabs button.active { background: var(--ik-accent, #945231); color: #fff; }
	.data-table { width: 100%; border-collapse: collapse; }
	.data-table th, .data-table td { text-align: left; padding: 10px 8px; border-bottom: 1px solid var(--ik-border, #e5e7eb); }
	.meta { font-size: 0.8rem; opacity: 0.7; }
	.badge { padding: 2px 8px; border-radius: 999px; font-size: 0.78rem; background: #e5e7eb; color: #1f2937; }
	.actions { display: flex; gap: 8px; align-items: center; }
	.actions button { padding: 5px 10px; border-radius: 6px; border: 1px solid #d1d5db; cursor: pointer; }
	.actions button.primary { background: var(--ik-accent, #945231); color: #fff; border-color: transparent; }
	.alert { padding: 10px 12px; border-radius: 6px; }
	.alert.error { background: #fee2e2; color: #991b1b; }
	.alert.success { background: #dcfce7; color: #166534; }
	.error-text { color: #b91c1c; font-size: 0.8rem; }
</style>
