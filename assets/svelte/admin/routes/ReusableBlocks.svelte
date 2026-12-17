<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import PageHeader from '$components/PageHeader.svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';

	interface ReusableItem {
		id: number;
		title: string;
		description: string | null;
		kind: 'synced' | 'pattern';
		category: string;
		rootType: string | null;
		siteId: number;
		isGlobal: boolean;
		isPublished: boolean;
		usageCount: number;
		editorUrl: string;
	}

	let { api }: { api: ApiClient } = $props();

	let items = $state<ReusableItem[]>([]);
	let loading = $state(true);
	let kindFilter = $state<string>('');
	let search = $state('');
	let busyId = $state<number | null>(null);
	let error = $state('');
	let notice = $state('');
	let loadSeq = 0;
	let searchTimer: ReturnType<typeof setTimeout> | null = null;

	async function load() {
		const seq = ++loadSeq;
		loading = true;
		error = '';
		try {
			const params = new URLSearchParams();
			if (kindFilter) params.set('kind', kindFilter);
			if (search.trim()) params.set('q', search.trim());
			const qs = params.toString();
			const res = await api.get<{ items?: ReusableItem[] }>(`/admin/reusable-blocks${qs ? `?${qs}` : ''}`);
			if (seq !== loadSeq) return;
			items = Array.isArray(res?.items) ? res.items : [];
		} catch (err) {
			if (seq !== loadSeq) return;
			error = err instanceof Error ? err.message : 'Failed to load reusable blocks';
		} finally {
			if (seq === loadSeq) {
				loading = false;
			}
		}
	}

	function scheduleSearch() {
		if (searchTimer) clearTimeout(searchTimer);
		searchTimer = setTimeout(() => {
			void load();
		}, 250);
	}

	async function togglePublish(item: ReusableItem) {
		busyId = item.id;
		error = '';
		notice = '';
		try {
			const action = item.isPublished ? 'unpublish' : 'publish';
			await api.post(`/admin/reusable-blocks/${item.id}/${action}`, {});
			notice = item.isPublished ? 'Unpublished.' : 'Published.';
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Action failed';
		} finally {
			busyId = null;
		}
	}

	async function renameItem(item: ReusableItem) {
		const nextTitle = window.prompt('Rename reusable block:', item.title);
		if (!nextTitle || nextTitle.trim() === '' || nextTitle.trim() === item.title) return;
		busyId = item.id;
		error = '';
		notice = '';
		try {
			await api.patch(`/admin/reusable-blocks/${item.id}`, { title: nextTitle.trim() });
			notice = 'Renamed.';
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Rename failed';
		} finally {
			busyId = null;
		}
	}

	async function removeItem(item: ReusableItem) {
		const forceMsg = item.usageCount > 0
			? `This Synced Component is used in ${item.usageCount} place(s). Detach all usages and delete?`
			: `Delete "${item.title}"?`;
		if (!window.confirm(forceMsg)) return;
		busyId = item.id;
		error = '';
		notice = '';
		try {
			const suffix = item.usageCount > 0 ? '?detach=1' : '';
			await api.delete(`/admin/reusable-blocks/${item.id}${suffix}`);
			notice = 'Deleted.';
			await load();
		} catch (err: any) {
			if (err?.status === 409) {
				if (!window.confirm(`${err.message}\n\nDetach usages and delete anyway?`)) {
					return;
				}
				try {
					await api.delete(`/admin/reusable-blocks/${item.id}?detach=1`);
					notice = 'Detached usages and deleted.';
					await load();
				} catch (forceErr) {
					error = forceErr instanceof Error ? forceErr.message : 'Delete failed';
				}
				return;
			}
			error = err instanceof Error ? err.message : 'Delete failed';
		} finally {
			busyId = null;
		}
	}

	onMount(() => {
		void load();
		return () => {
			if (searchTimer) clearTimeout(searchTimer);
		};
	});
</script>

<div class="iikiti-admin-page">
	<PageHeader
		title="Reusable Blocks"
		description="Manage Synced Components (edit once, update everywhere) and Starter Patterns."
	/>

	{#if error}
		<div class="iikiti-admin-banner iikiti-admin-banner--error" role="alert">{error}</div>
	{/if}
	{#if notice}
		<div class="iikiti-admin-banner iikiti-admin-banner--info" role="status">{notice}</div>
	{/if}

	<div class="iikiti-admin-toolbar" style="display:flex;gap:12px;margin-bottom:16px;flex-wrap:wrap;">
		<select aria-label="Filter by type" bind:value={kindFilter} onchange={() => load()}>
			<option value="">All types</option>
			<option value="synced">Synced Components</option>
			<option value="pattern">Starter Patterns</option>
		</select>
		<input
			type="search"
			aria-label="Search reusable blocks"
			placeholder="Search by title or slug…"
			bind:value={search}
			oninput={scheduleSearch}
			style="min-width:240px;"
		/>
	</div>

	{#if loading}
		<p>Loading reusable blocks…</p>
	{:else if items.length === 0}
		<p>No reusable blocks found. Save any block or container from the front-end editor to create one.</p>
	{:else}
		{#snippet titleCell(item: ReusableItem)}
			<strong>{item.title}</strong>
			{#if item.description}
				<div style="font-size:0.85rem;opacity:0.75;">{item.description}</div>
			{/if}
		{/snippet}

		{#snippet actionsCell(item: ReusableItem)}
			<div style="display:flex;gap:6px;flex-wrap:wrap;">
				<a class="iikiti-btn iikiti-btn--small" href={item.editorUrl} target="_blank" rel="noopener noreferrer">
					Edit Blocks
				</a>
				<button type="button" class="iikiti-btn iikiti-btn--small" disabled={busyId === item.id} onclick={() => renameItem(item)}>
					Rename
				</button>
				<button type="button" class="iikiti-btn iikiti-btn--small" disabled={busyId === item.id} onclick={() => togglePublish(item)}>
					{item.isPublished ? 'Unpublish' : 'Publish'}
				</button>
				<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" disabled={busyId === item.id} onclick={() => removeItem(item)}>
					Delete
				</button>
			</div>
		{/snippet}

		{@const columns: DataTableColumn<ReusableItem>[] = [
			{ key: 'title', label: 'Title', cell: titleCell },
			{
				key: 'kind',
				label: 'Type',
				render: (v) => (v === 'synced' ? 'Synced Component' : 'Starter Pattern'),
			},
			{ key: 'category', label: 'Category' },
			{
				key: 'isGlobal',
				label: 'Scope',
				render: (v) => (v ? 'Global' : 'Site'),
			},
			{
				key: 'usageCount',
				label: 'Usage',
				sortValue: (row) => (row.kind === 'synced' ? row.usageCount : -1),
				render: (_v, row) => (row.kind === 'synced' ? String(row.usageCount) : '—'),
			},
			{
				key: 'isPublished',
				label: 'Status',
				render: (v) => (v ? 'Published' : 'Draft'),
			},
			{ key: 'actions', label: 'Actions', sortable: false, cell: actionsCell },
		]}

		<DataTable
			data={items}
			{columns}
			rowKey={(row) => row.id}
			emptyMessage="No reusable blocks found. Save any block or container from the front-end editor to create one."
		/>
	{/if}
</div>
