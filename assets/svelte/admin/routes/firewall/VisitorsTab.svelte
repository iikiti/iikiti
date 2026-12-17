<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import type { FirewallScope, FirewallVisitor, PagedResult } from '$types';
	import LoadingState from '$components/LoadingState.svelte';
	import Badge from '$components/Badge.svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import { serializeSortParam, type SortSpec } from '$lib/dataTable';
	import { errorMessage, formatTimestamp } from './firewallHelpers';

	interface Props {
		api: ApiClient;
		scope: FirewallScope;
		siteId: string | null;
		onNotify: (message: string) => void;
		onError: (message: string) => void;
	}

	let { api, scope, siteId, onNotify, onError }: Props = $props();

	let loading = $state(true);
	let visitors = $state<PagedResult<FirewallVisitor>>({
		members: [],
		totalItems: 0,
		itemsPerPage: 25,
		currentPage: 1,
	});
	let currentPage = $state(1);
	let sorts = $state<SortSpec[]>([{ key: 'lastSeenAt', direction: 'desc' }]);
	let search = $state('');
	let statusFilter = $state('');
	let loadSeq = 0;

	const isGlobal = $derived(scope === 'global');

	async function load(page = currentPage): Promise<void> {
		const seq = ++loadSeq;
		loading = true;
		try {
			const params: Record<string, string | number> = {
				page,
				itemsPerPage: 25,
			};
			const sortStr = serializeSortParam(sorts);
			if (sortStr) params.sort = sortStr;
			if (search.trim()) params.search = search.trim();
			if (statusFilter) params.status = statusFilter;

			const res = await api.getFirewallVisitors(scope, siteId, params);
			if (seq !== loadSeq) return;
			visitors = res;
			currentPage = page;
		} catch (cause) {
			if (seq !== loadSeq) return;
			onError(errorMessage(cause, 'Unable to load visitor logs.'));
		} finally {
			if (seq === loadSeq) {
				loading = false;
			}
		}
	}

	async function banVisitor(row: FirewallVisitor): Promise<void> {
		if (!confirm(`Ban ${row.ipAddress} globally for 1 hour?`)) {
			return;
		}
		try {
			await api.createFirewallBan({
				cidr: row.ipAddress,
				reasonCode: 'manual',
				reasonMessage: row.hostname ? `Banned visitor ${row.hostname}` : 'Banned from firewall visitors list',
				ttlSeconds: 3600,
			});
			onNotify(`Banned ${row.ipAddress} for 1 hour.`);
		} catch (cause) {
			onError(errorMessage(cause, `Unable to ban ${row.ipAddress}.`));
		}
	}

	function statusBadge(status: string): 'success' | 'warning' | 'danger' | 'info' {
		if (status === 'resolved') return 'success';
		if (status === 'pending') return 'warning';
		if (status === 'failed') return 'danger';
		return 'info';
	}

	const columns = $derived<DataTableColumn<FirewallVisitor>[]>([
		{ key: 'ipAddress', label: 'IP Address', cell: ipCell },
		{ key: 'hostname', label: 'Hostname', cell: hostnameCell },
		{ key: 'hostnameStatus', label: 'DNS Status', cell: statusCell },
		{ key: 'hitCount', label: 'Hits', align: 'right' },
		{ key: 'lastAction', label: 'Last Action' },
		{ key: 'lastPath', label: 'Last Path', sortable: false },
		{ key: 'lastSeenAt', label: 'Last Seen', render: (v: string | null) => formatTimestamp(v) },
		{ key: 'firstSeenAt', label: 'First Seen', optional: true, defaultVisible: false, render: (v: string | null) => formatTimestamp(v) },
		...(isGlobal ? [{ key: '_actions', label: 'Actions', sortable: false, cell: actionsCell }] : []),
	]);

	onMount(() => {
		void load(1);
	});
</script>

{#snippet ipCell(row: FirewallVisitor)}
	<div class="font-mono text-xs">{row.ipAddress}</div>
	{#if row.ipChain && row.ipChain.length > 1}
		<div class="text-[11px] text-text-muted">Chain: {row.ipChain.join(' → ')}</div>
	{/if}
{/snippet}

{#snippet hostnameCell(row: FirewallVisitor)}
	{#if row.hostname}
		<span class="font-mono text-xs">{row.hostname}</span>
		{#if row.hostnameVerified}
			<Badge status="success">FCrDNS</Badge>
		{/if}
	{:else}
		<span class="text-text-muted">—</span>
	{/if}
{/snippet}

{#snippet statusCell(row: FirewallVisitor)}
	<Badge status={statusBadge(row.hostnameStatus)}>{row.hostnameStatus}</Badge>
{/snippet}

{#snippet actionsCell(row: FirewallVisitor)}
	<button
		type="button"
		class="admin-btn admin-btn-secondary admin-btn-sm"
		onclick={() => banVisitor(row)}
	>
		Ban 1h
	</button>
{/snippet}

<div class="space-y-4">
	<div class="flex flex-wrap items-end justify-between gap-3">
		<p class="text-sm text-text-muted">
			Aggregated visitor IP addresses observed by the firewall. Hostnames are resolved asynchronously in the background.
		</p>
		<form
			class="flex flex-wrap items-center gap-2"
			onsubmit={(e) => {
				e.preventDefault();
				void load(1);
			}}
		>
			<input
				type="search"
				class="admin-input admin-input-sm"
				placeholder="Filter IP or hostname…"
				aria-label="Filter visitors by IP or hostname"
				bind:value={search}
			/>
			<select class="admin-input admin-input-sm" aria-label="Filter by DNS status" bind:value={statusFilter} onchange={() => load(1)}>
				<option value="">All DNS statuses</option>
				<option value="resolved">Resolved</option>
				<option value="pending">Pending</option>
				<option value="unresolved">Unresolved</option>
				<option value="failed">Failed</option>
			</select>
			<button type="submit" class="admin-btn admin-btn-secondary admin-btn-sm">Filter</button>
		</form>
	</div>

	{#if loading}
		<LoadingState label="Loading visitors…" />
	{:else}
		<DataTable
			data={visitors}
			{columns}
			tableId="firewall-visitors"
			{sorts}
			onSortChange={(next) => {
				sorts = next;
				void load(1);
			}}
			onPageChange={(page) => {
				void load(page);
			}}
			emptyMessage="No visitors logged yet."
		/>
	{/if}
</div>
