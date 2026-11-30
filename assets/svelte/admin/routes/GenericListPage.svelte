<script lang="ts">
	import DataTable from '$components/DataTable.svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';
	import EmptyState from '$components/EmptyState.svelte';
	import Pagination from '$components/Pagination.svelte';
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
	let loadSeq = 0;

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
			const res = await api.request(`${screen.apiPath}${sep}page=${page}`);
			if (seq !== loadSeq) return;
			data = res && !res.members ? api.parsePaged(res, page) : res;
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
		if (screen) {
			currentPage = 1;
			load(1);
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
			data={data}
			{columns}
			onRowClick={(row: Record<string, any>) => {
				if (onRowClick) {
					onRowClick(row);
				} else if (screen?.config?.editPath && row?.id !== undefined) {
					window.location.hash = `#${screen.config.editPath}?id=${encodeURIComponent(String(row.id))}`;
				}
			}}
		/>
		<Pagination
			currentPage={currentPage}
			totalPages={data.itemsPerPage > 0 ? Math.max(1, Math.ceil(data.totalItems / data.itemsPerPage)) : 1}
			totalItems={data.totalItems}
			itemsPerPage={data.itemsPerPage}
			onPageChange={(page: number) => {
				currentPage = page;
				load(page);
			}}
		/>
	{/if}
{/if}
