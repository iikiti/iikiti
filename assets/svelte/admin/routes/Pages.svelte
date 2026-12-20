<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import PageHeader from '$components/PageHeader.svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import { sortRows, type SortSpec } from '$lib/dataTable';
	import BulkContentActionBar from '../components/BulkContentActionBar.svelte';
	import ExportToolbarButton from '../../shared/components/export/ExportToolbarButton.svelte';
	import ImpactGraphModal from '$components/ImpactGraphModal.svelte';
	import UsedByBadge from '$components/UsedByBadge.svelte';

	interface PageItem {
		id: number;
		title: string;
		slug: string | null;
		path: string;
		parentId: number | null;
		position: number;
		isPublished: boolean;
		publishState: string;
		locales: string[];
		editorUrl: string | null;
	}

	interface PageTreeRow {
		item: PageItem;
		depth: number;
	}

	let { api }: { api: ApiClient } = $props();

	let items = $state<PageItem[]>([]);
	let supportedLocales = $state<string[]>([]);
	let search = $state('');
	let loading = $state(true);
	let saving = $state(false);
	let error = $state('');
	let notice = $state('');
	let creating = $state<{ title: string; slug: string; parentId: number | null } | null>(null);
	let selectedIds = $state<number[]>([]);
	let tableSorts = $state<SortSpec[]>([]);
	let loadSeq = 0;

	const selectedBulkItems = $derived(
		items
			.filter((p) => selectedIds.includes(p.id))
			.map((p) => ({ objectType: 'page' as const, objectId: p.id, title: p.title })),
	);
	const allSelected = $derived(items.length > 0 && items.every((p) => selectedIds.includes(p.id)));

	function toggleSelectAll() {
		selectedIds = allSelected ? [] : items.map((p) => p.id);
	}

	function toggleSelect(id: number) {
		selectedIds = selectedIds.includes(id) ? selectedIds.filter((x) => x !== id) : [...selectedIds, id];
	}
	let searchTimer: ReturnType<typeof setTimeout> | null = null;

	const orderedTree = $derived.by(() => {
		const byParent = new Map<number | null, PageItem[]>();
		const idSet = new Set(items.map((p) => p.id));
		for (const item of items) {
			const pid = item.parentId && idSet.has(item.parentId) ? item.parentId : null;
			const list = byParent.get(pid) ?? [];
			list.push(item);
			byParent.set(pid, list);
		}
		const flat: Array<{ item: PageItem; depth: number }> = [];
		const visited = new Set<number>();
		const walk = (pid: number | null, depth: number) => {
			for (const child of byParent.get(pid) ?? []) {
				if (visited.has(child.id)) continue;
				visited.add(child.id);
				flat.push({ item: child, depth });
				walk(child.id, depth + 1);
			}
		};
		walk(null, 0);
		return flat;
	});

	async function load() {
		const seq = ++loadSeq;
		loading = true;
		error = '';
		try {
			const qs = search.trim() ? `?q=${encodeURIComponent(search.trim())}` : '';
			const res = await api.get<{ items?: PageItem[]; supportedLocales?: string[] }>(`/admin/pages/tree${qs}`);
			if (seq !== loadSeq) return;
			items = Array.isArray(res?.items) ? res.items : [];
			void loadReferenceCounts(items);
			supportedLocales = Array.isArray(res?.supportedLocales) ? res.supportedLocales : [];
		} catch (err) {
			if (seq !== loadSeq) return;
			error = err instanceof Error ? err.message : 'Failed to load pages';
		} finally {
			if (seq === loadSeq) {
				loading = false;
			}
		}
	}

	function scheduleSearch() {
		selectedIds = [];
		if (searchTimer) clearTimeout(searchTimer);
		searchTimer = setTimeout(() => {
			void load();
		}, 250);
	}

	async function createPage(event: SubmitEvent) {
		event.preventDefault();
		if (!creating || saving) return;
		saving = true;
		error = '';
		notice = '';
		try {
			await api.post('/admin/pages', creating);
			notice = 'Page created.';
			creating = null;
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to create page';
		} finally {
			saving = false;
		}
	}

	async function clonePage(item: PageItem) {
		error = '';
		notice = '';
		try {
			await api.post(`/admin/pages/${item.id}/clone`, {});
			notice = `Cloned "${item.title}".`;
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to clone page';
		}
	}

	async function addLocaleVariant(item: PageItem) {
		const fallback = supportedLocales[0] ?? 'fr-FR';
		const locale = window.prompt('Enter BCP 47 locale tag (e.g. fr-FR, es-ES):', fallback);
		if (!locale || !locale.trim()) return;
		error = '';
		notice = '';
		try {
			await api.post(`/admin/pages/${item.id}/variants`, { locale: locale.trim() });
			notice = `Added ${locale.trim()} variant for "${item.title}".`;
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to add locale variant';
		}
	}

	let deletingPage = $state<PageItem | null>(null);
	let inspectingPage = $state<PageItem | null>(null);
	let refCounts = $state<Record<string, { usedByCount: number; brokenOutgoingCount: number }>>({});

	const deletingChildCount = $derived(
		deletingPage ? items.filter((p) => p.parentId === deletingPage!.id).length : 0,
	);

	async function loadReferenceCounts(pageItems: PageItem[]) {
		if (!pageItems.length) {
			refCounts = {};
			return;
		}
		const merged: Record<string, { usedByCount: number; brokenOutgoingCount: number }> = {};
		const payload = pageItems.map((p) => ({ type: 'page', id: String(p.id) }));
		for (let i = 0; i < payload.length; i += 200) {
			try {
				const res = await api.getReferenceCounts(payload.slice(i, i + 200));
				if (res?.counts && typeof res.counts === 'object') {
					Object.assign(merged, res.counts);
				}
			} catch {
				// Non-fatal: list remains usable without badges.
			}
		}
		refCounts = merged;
	}

	function deletePage(item: PageItem) {
		deletingPage = item;
	}

	async function confirmDeletePage(opts: { force: boolean }) {
		const item = deletingPage;
		if (!item) return;
		error = '';
		notice = '';
		const suffix = opts.force ? '?force=1' : '';
		await api.delete(`/admin/pages/${item.id}${suffix}`);
		notice = opts.force ? 'Page deleted and references updated.' : 'Page deleted.';
		deletingPage = null;
		await load();
	}

	onMount(() => {
		void load();
		return () => {
			if (searchTimer) clearTimeout(searchTimer);
		};
	});
</script>

<div class="iikiti-admin-page">
	<PageHeader title="Pages & Content Tree" description="Organize hierarchical pages, URLs, and localized variants." />

	{#if error}
		<div class="iikiti-admin-banner iikiti-admin-banner--error" role="alert">{error}</div>
	{/if}
	{#if notice}
		<div class="iikiti-admin-banner iikiti-admin-banner--info" role="status">{notice}</div>
	{/if}

	<div style="display:flex;gap:12px;margin-bottom:16px;flex-wrap:wrap;">
		<button type="button" class="iikiti-btn iikiti-btn--primary" onclick={() => (creating = { title: '', slug: '', parentId: null })}>
			+ New Root Page
		</button>
		<input type="search" aria-label="Search pages or paths" placeholder="Search pages or paths…" bind:value={search} oninput={scheduleSearch} style="min-width:240px;" />
		<ExportToolbarButton datasetKey="pages" {selectedIds} {api} label="Export Pages" className="iikiti-btn" />
	</div>

	{#if creating}
		<form class="iikiti-admin-card" style="padding:16px;margin-bottom:16px;display:flex;flex-direction:column;gap:10px;" onsubmit={createPage}>
			<h2>{creating.parentId ? `New Child Page (under #${creating.parentId})` : 'New Root Page'}</h2>
			<label><span>Title</span><input type="text" bind:value={creating.title} required /></label>
			<label><span>Slug (optional)</span><input type="text" bind:value={creating.slug} placeholder="auto-generated-from-title" /></label>
			<div style="display:flex;gap:8px;">
				<button type="submit" class="iikiti-btn iikiti-btn--primary" disabled={saving}>{saving ? 'Creating…' : 'Create Page'}</button>
				<button type="button" class="iikiti-btn" onclick={() => (creating = null)}>Cancel</button>
			</div>
		</form>
	{/if}

	{#if loading}
		<p>Loading pages…</p>
	{:else if orderedTree.length === 0}
		<p>No pages found.</p>
	{:else}
		{#snippet selectAllHeader()}
			<input type="checkbox" checked={allSelected} onchange={toggleSelectAll} aria-label="Select all pages" />
		{/snippet}

		{#snippet selectCell(row: PageTreeRow)}
			<input type="checkbox" checked={selectedIds.includes(row.item.id)} onchange={() => toggleSelect(row.item.id)} aria-label={`Select ${row.item.title || row.item.id}`} />
		{/snippet}

		{#snippet titleCell(row: PageTreeRow)}
			<div style={tableSorts.length === 0 && row.depth > 0 ? `padding-left:${row.depth * 20}px;` : ''}>
				{#if tableSorts.length === 0 && row.depth > 0}<span style="opacity:0.5;">↳ </span>{/if}
				<strong>{row.item.title || '(Untitled)'}</strong>
			</div>
		{/snippet}

		{#snippet pathCell(row: PageTreeRow)}
			<code>/{row.item.path.replace(/^\/+/, '')}</code>
		{/snippet}

		{#snippet localesCell(row: PageTreeRow)}
			<div style="display:flex;gap:4px;flex-wrap:wrap;">
				{#each row.item.locales as loc (loc)}
					<a class="iikiti-btn iikiti-btn--small" href="/{row.item.path.replace(/^\/+/, '')}?edit&contentLocale={encodeURIComponent(loc)}" target="_blank" rel="noopener noreferrer">{loc}</a>
				{/each}
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => addLocaleVariant(row.item)}>+ Locale</button>
			</div>
		{/snippet}

		{#snippet actionsCell(row: PageTreeRow)}
			<div style="display:flex;gap:6px;flex-wrap:wrap;">
				{#if row.item.editorUrl}
					<a class="iikiti-btn iikiti-btn--small" href={row.item.editorUrl} target="_blank" rel="noopener noreferrer">Edit</a>
				{/if}
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => (creating = { title: '', slug: '', parentId: row.item.id })}>+ Child</button>
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => clonePage(row.item)}>Clone</button>
				<UsedByBadge
					usedByCount={refCounts[`page:${row.item.id}`]?.usedByCount ?? 0}
					brokenCount={refCounts[`page:${row.item.id}`]?.brokenOutgoingCount ?? 0}
					onclick={() => (inspectingPage = row.item)}
				/>
				<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => deletePage(row.item)}>Delete</button>
			</div>
		{/snippet}

		{@const columns: DataTableColumn<PageTreeRow>[] = [
			{ key: 'select', label: '', sortable: false, headerClass: 'w-8', header: selectAllHeader, cell: selectCell },
			{
				key: 'title',
				label: 'Title',
				sortValue: (row) => row.item.title || '',
				cell: titleCell,
			},
			{
				key: 'path',
				label: 'Path',
				sortValue: (row) => row.item.path.replace(/^\/+/, ''),
				cell: pathCell,
			},
			{
				key: 'status',
				label: 'Status',
				sortValue: (row) => (row.item.isPublished ? 'Published' : row.item.publishState || 'Draft'),
				render: (_v, row) => (row.item.isPublished ? 'Published' : row.item.publishState || 'Draft'),
			},
			{
				key: 'locales',
				label: 'Locales',
				sortValue: (row) => row.item.locales.join(','),
				cell: localesCell,
			},
			{ key: 'actions', label: 'Actions', sortable: false, cell: actionsCell },
		]}

		{@const displayRows = tableSorts.length === 0 ? orderedTree : sortRows(orderedTree, tableSorts, columns)}

		<DataTable
			data={displayRows}
			{columns}
			sorts={tableSorts}
			onSortChange={(next) => (tableSorts = next)}
			rowKey={(row) => row.item.id}
			emptyMessage="No pages found."
		/>
		<BulkContentActionBar
			{api}
			selectedItems={selectedBulkItems}
			{supportedLocales}
			onClear={() => (selectedIds = [])}
			onCompleted={() => { selectedIds = []; void load(); }}
		/>
	{/if}

	<ImpactGraphModal
		open={deletingPage !== null}
		targetType="page"
		targetId={deletingPage?.id ?? ''}
		targetLabel={deletingPage?.title ?? ''}
		action="delete"
		extraWarning={deletingChildCount > 0 ? `This page has ${deletingChildCount} child page(s) that will be reparented upon deletion.` : ''}
		requireForce={deletingChildCount > 0}
		apiClient={api}
		onConfirm={confirmDeletePage}
		onClose={() => (deletingPage = null)}
	/>
	<ImpactGraphModal
		open={inspectingPage !== null}
		targetType="page"
		targetId={inspectingPage?.id ?? ''}
		targetLabel={inspectingPage?.title ?? ''}
		action="inspect"
		apiClient={api}
		onClose={() => (inspectingPage = null)}
	/>
</div>
