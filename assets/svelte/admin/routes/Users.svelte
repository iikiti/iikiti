<script lang="ts">
	import { onMount } from 'svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import ExportToolbarButton from '../../shared/components/export/ExportToolbarButton.svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';
	import { ensureTemporal, formatDateTime, hasNativeTemporal } from '$iikiti/time/temporal.js';
	import { serializeSortParam, type SortSpec } from '$lib/dataTable';
	import type { PagedResult, UserResource } from '$types/index';

	interface Props {
		api: any;
		debug?: boolean;
	}

	let { api, debug = false }: Props = $props();

	let users: PagedResult<UserResource> | null = $state(null);
	let loading = $state(true);
	let error: string | null = $state(null);
	let currentPage = $state(1);
	let sorts = $state<SortSpec[]>([{ key: 'id', direction: 'asc' }]);
	let selectedUserIds = $state<number[]>([]);
	let temporalReady = $state(hasNativeTemporal());

	$effect(() => {
		if (!temporalReady) {
			ensureTemporal().then(() => (temporalReady = true)).catch(() => {});
		}
	});

	function formatTimestamp(value: string | null | undefined): string {
		if (!value) return 'Never';
		if (!temporalReady) return value;
		try {
			return formatDateTime(value, { kind: 'datetime', style: 'medium' });
		} catch {
			return value;
		}
	}

	const columns: DataTableColumn<UserResource>[] = [
		{ key: 'id', label: 'ID', sortable: true },
		{ key: 'username', label: 'Username', sortable: true },
		{
			key: 'emails',
			label: 'Email',
			sortable: false,
			render: (val: any) => Array.isArray(val) ? val.join(', ') : String(val ?? ''),
		},
		{
			key: 'groupIds',
			label: 'Groups',
			sortable: false,
			render: (val: any) => Array.isArray(val) ? val.join(', ') : '',
		},
		{
			key: 'lastLoginAt',
			label: 'Last Login',
			sortable: true,
			optional: true,
			defaultVisible: false,
			render: (val: string | null | undefined) => formatTimestamp(val),
		},
	];

	async function load(page = currentPage) {
		loading = true;
		error = null;
		try {
			const params: Record<string, string | number> = { page, itemsPerPage: 25 };
			const sortStr = serializeSortParam(sorts);
			if (sortStr) params.sort = sortStr;
			users = await api.getUsers(params);
			currentPage = page;
		} catch (e: any) {
			error = e.message ?? 'Failed to load users';
		} finally {
			loading = false;
		}
	}

	onMount(() => {
		void load(1);
	});
</script>

<PageHeader title="Users" description="List of all user accounts in the system." />

{#if error}
	<ErrorBoundary message={error} onRetry={() => load(currentPage)} />
{:else if loading}
	<LoadingState label="Loading users…" />
{:else}
	<DataTable
		data={users ?? { members: [], totalItems: 0, itemsPerPage: 25, currentPage: 1 }}
		{columns}
		tableId="admin-users"
		selectable={true}
		selectedKeys={selectedUserIds}
		onSelectionChange={(keys) => {
			selectedUserIds = keys.map((k) => Number(k)).filter((n) => Number.isInteger(n) && n > 0);
		}}
		{sorts}
		onSortChange={(next) => {
			sorts = next;
			void load(1);
		}}
		onPageChange={(page) => {
			void load(page);
		}}
	>
		{#snippet toolbar()}
			<ExportToolbarButton datasetKey="users" selectedIds={selectedUserIds} {api} label="Export Users" className="admin-btn admin-btn-secondary admin-btn-sm" />
			{#if selectedUserIds.length > 0}
				<button type="button" class="admin-btn admin-btn-secondary admin-btn-sm" onclick={() => (selectedUserIds = [])}>
					Clear selection ({selectedUserIds.length})
				</button>
			{/if}
		{/snippet}
	</DataTable>
{/if}
