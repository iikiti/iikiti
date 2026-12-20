<script lang="ts">
	import {
		PageHeader,
		Badge,
		Button,
		DataTable,
		Pagination,
		LoadingState,
		EmptyState,
	} from '@iikiti/ui';
	import { sanitizeAdminHref } from '../../shared/lib/referenceUrl.js';
	import type { ApiClient } from '../../shared/lib/api.js';

	let { api }: { api: ApiClient } = $props();

	let loading = $state(true);
	let rebuilding = $state(false);
	let error = $state('');
	let notice = $state('');
	let items = $state<any[]>([]);
	let total = $state(0);
	let page = $state(1);
	const limit = 50;

	let sourceType = $state('');
	let targetType = $state('');
	let reason = $state('');
	let loadSeq = 0;

	const totalPages = $derived(Math.max(1, Math.ceil(total / limit)));

	async function load() {
		const seq = ++loadSeq;
		loading = true;
		error = '';
		try {
			const res = await api.getBrokenReferences({
				sourceType,
				targetType,
				reason,
				page,
				limit,
			});
			if (seq !== loadSeq) return;
			items = Array.isArray(res?.items) ? res.items : [];
			total = Number(res?.total ?? 0);
		} catch (err: any) {
			if (seq !== loadSeq) return;
			error = err?.body?.error || err?.message || 'Failed to load broken references.';
		} finally {
			if (seq === loadSeq) {
				loading = false;
			}
		}
	}

	async function handleRebuild() {
		rebuilding = true;
		notice = '';
		error = '';
		try {
			const res = await api.rebuildReferences({ sourceType });
			notice = `Rebuilt reference index (${res?.sourcesProcessed ?? 0} sources processed).`;
			await load();
		} catch (err: any) {
			error = err?.body?.error || err?.message || 'Failed to rebuild reference index.';
		} finally {
			rebuilding = false;
		}
	}

	$effect(() => {
		void sourceType;
		void targetType;
		void reason;
		void page;
		void load();
	});

	const columns = [
		{ key: 'sourceLabel', label: 'Source Entity', cell: sourceCell },
		{ key: 'relationType', label: 'Relation / Field', cell: relationCell },
		{ key: 'targetId', label: 'Broken Target', cell: targetCell },
		{ key: 'brokenReason', label: 'Reason', cell: reasonCell },
		{ key: 'updatedAt', label: 'Updated' },
		{ key: 'actions', label: '', sortable: false, cell: actionsCell },
	];
</script>

{#snippet sourceCell(row: any)}
	<div class="flex items-center gap-2">
		<Badge status="info" outline={true}>{row.sourceType.replace(/_/g, ' ')}</Badge>
		<span class="font-medium">{row.sourceLabel}</span>
	</div>
{/snippet}

{#snippet relationCell(row: any)}
	<span class="text-xs text-text-muted">{row.relationType}</span>
	{#if row.fieldPath}
		<div class="font-mono text-[11px] text-text-muted">{row.fieldPath}</div>
	{/if}
{/snippet}

{#snippet targetCell(row: any)}
	<span class="text-xs font-medium">{row.targetType.replace(/_/g, ' ')}</span>
	<div class="font-mono text-[11px] text-text-muted">{row.targetKey || row.targetId}</div>
{/snippet}

{#snippet reasonCell(row: any)}
	<Badge status="danger" outline={true}>
		{(row.brokenReason || 'target_not_found').replace(/_/g, ' ')}
	</Badge>
{/snippet}

{#snippet actionsCell(row: any)}
	{@const safeHref = sanitizeAdminHref(row.sourceAdminUrl)}
	{#if safeHref}
		<a href={safeHref} class="text-xs font-medium text-accent hover:underline">Edit Source</a>
	{:else}
		<span class="text-xs text-text-muted">—</span>
	{/if}
{/snippet}

<div class="space-y-4">
	<PageHeader
		title="Broken References"
		description="Cross-entity links, embeds, redirects, and menu items pointing to deleted, unpublished, or missing targets."
		actions={[
			{
				label: rebuilding ? 'Rebuilding…' : 'Rebuild Index',
				onclick: handleRebuild,
			},
		]}
	/>

	{#if notice}
		<div role="status" class="rounded-md border border-success/40 bg-success-subtle/50 px-3 py-2 text-sm text-success-dark">
			{notice}
		</div>
	{/if}
	{#if error}
		<div role="alert" class="rounded-md border border-danger/40 bg-danger-subtle/50 px-3 py-2 text-sm text-danger">
			{error}
		</div>
	{/if}

	<div class="flex flex-wrap items-end gap-3 rounded-md border border-border bg-surface p-3 text-sm">
		<label class="flex flex-col gap-1">
			<span class="text-xs text-text-muted">Source Type</span>
			<select bind:value={sourceType} class="rounded border border-border bg-surface px-2 py-1 text-xs" onchange={() => { page = 1; }}>
				<option value="">All</option>
				<option value="page">Page</option>
				<option value="reusable_block">Reusable Block</option>
				<option value="custom_content_entry">Custom Content Entry</option>
				<option value="navigation_menu">Navigation Menu</option>
				<option value="template">Template</option>
				<option value="shell">Shell</option>
				<option value="form">Form</option>
				<option value="redirect">Redirect</option>
				<option value="pipeline">Pipeline</option>
				<option value="product">Product</option>
			</select>
		</label>

		<label class="flex flex-col gap-1">
			<span class="text-xs text-text-muted">Target Type</span>
			<select bind:value={targetType} class="rounded border border-border bg-surface px-2 py-1 text-xs" onchange={() => { page = 1; }}>
				<option value="">All</option>
				<option value="page">Page</option>
				<option value="reusable_block">Reusable Block</option>
				<option value="custom_content_entry">Custom Content Entry</option>
				<option value="navigation_menu">Navigation Menu</option>
				<option value="template">Template</option>
				<option value="form">Form</option>
				<option value="product">Product</option>
				<option value="internal_path">Internal Path</option>
			</select>
		</label>

		<label class="flex flex-col gap-1">
			<span class="text-xs text-text-muted">Reason</span>
			<select bind:value={reason} class="rounded border border-border bg-surface px-2 py-1 text-xs" onchange={() => { page = 1; }}>
				<option value="">All</option>
				<option value="target_deleted">Deleted</option>
				<option value="target_unpublished">Unpublished</option>
				<option value="target_archived">Archived</option>
				<option value="target_disabled">Disabled</option>
				<option value="path_changed">Path changed</option>
				<option value="target_not_found">Not found</option>
			</select>
		</label>

		<Button size="sm" variant="secondary" onclick={() => { sourceType = ''; targetType = ''; reason = ''; page = 1; }}>
			Clear Filters
		</Button>
	</div>

	{#if loading}
		<LoadingState label="Loading broken references…" />
	{:else if items.length === 0}
		<EmptyState title="No broken references found" description="All indexed cross-entity references resolve to live targets." />
	{:else}
		<DataTable
			data={items}
			{columns}
			showPagination={false}
			rowKey={(row: any) => row.id}
			emptyMessage="All indexed cross-entity references resolve to live targets."
		/>

		<Pagination
			currentPage={page}
			{totalPages}
			totalItems={total}
			itemsPerPage={limit}
			onPageChange={(next: number) => { page = next; }}
		/>
	{/if}
</div>
