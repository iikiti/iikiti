<script lang="ts">
	import { untrack } from 'svelte';
	import DataTable from '$components/DataTable.svelte';
	import ExportToolbarButton from '../../shared/components/export/ExportToolbarButton.svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';
	import EmptyState from '$components/EmptyState.svelte';
	import { serializeSortParam, type SortSpec } from '$lib/dataTable';
	import type { AdminScreen, PagedResult } from '$types';

	interface Props {
		api: any;
		debug?: boolean;
		screen: AdminScreen | null;
		onRowClick?: (row: Record<string, any>) => void;
	}

	let { api, debug = false, screen, onRowClick }: Props = $props();

	let data: PagedResult<any> | null = $state(null);
	let loading = $state(true);
	let error: string | null = $state(null);
	let currentPage = $state(1);
	let sorts = $state<SortSpec[]>([]);
	let selectedIds = $state<number[]>([]);
	let loadSeq = 0;

	const exportDataset = $derived(typeof screen?.config?.exportDataset === 'string' ? screen.config.exportDataset : '');

	const columns = $derived(screen?.config?.columns ?? []);

	async function load(page = currentPage) {
		if (!screen?.apiPath) {
			error = 'No API path configured for this screen.';
			loading = false;
			return;
		}

		const seq = ++loadSeq;
		loading = true;
		error = null;
		try {
			const sep = screen.apiPath.includes('?') ? '&' : '?';
			const sortStr = serializeSortParam(sorts);
			const sortQs = sortStr ? `&sort=${encodeURIComponent(sortStr)}` : '';
			const res = await api.request(`${screen.apiPath}${sep}page=${page}${sortQs}`);
			if (seq !== loadSeq) return;
			data = res && !res.members ? api.parsePaged(res, page) : res;
			currentPage = page;
		} catch (e: any) {
			if (seq !== loadSeq) return;
			error = e.message ?? 'Failed to load data';
		} finally {
			if (seq === loadSeq) {
				loading = false;
			}
		}
	}

	$effect(() => {
		const target = screen?.apiPath ?? screen?.path;
		if (target) {
			untrack(() => {
				currentPage = 1;
				sorts = [];
				selectedIds = [];
				void load(1);
			});
		}
	});
</script>

{#if !screen}
	<ErrorBoundary message="No screen configuration found." />
{:else}
	<PageHeader title={screen.title} description={screen.description} />

	{#if error}
		<ErrorBoundary message={error} onRetry={() => load(currentPage)} />
	{:else if loading}
		<LoadingState label={`Loading ${screen.title}…`} />
	{:else if data && data.totalItems === 0}
		<EmptyState title={`No ${screen.title.toLowerCase()} found`} description="There are no records to display yet." />
	{:else if data}
		<DataTable
			{data}
			{columns}
			{sorts}
			selectable={Boolean(exportDataset)}
			selectedKeys={selectedIds}
			onSelectionChange={(keys) => {
				selectedIds = keys.map((k) => Number(k)).filter((n) => Number.isInteger(n) && n > 0);
			}}
			onSortChange={(next) => {
				sorts = next;
				void load(1);
			}}
			onPageChange={(page: number) => {
				void load(page);
			}}
			onRowClick={(row: Record<string, any>) => {
				if (onRowClick) {
					onRowClick(row);
				} else if (screen?.config?.editPath && row?.id !== undefined) {
					window.location.hash = `#${screen.config.editPath}?id=${encodeURIComponent(String(row.id))}`;
				}
			}}
		>
			{#snippet toolbar()}
				{#if exportDataset}
					<ExportToolbarButton datasetKey={exportDataset} {selectedIds} {api} label="Export" className="admin-btn admin-btn-secondary admin-btn-sm" />
				{/if}
			{/snippet}
		</DataTable>
	{/if}
{/if}
