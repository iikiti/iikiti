<script lang="ts" generics="T extends Record<string, any> = any">
	import type { Snippet } from 'svelte';
	import type { PagedResult } from '$types';
	import Icon from './Icon.svelte';
	import Pagination from './Pagination.svelte';
	import Popover from './Popover.svelte';
	import {
		loadColumnVisibility,
		paginateRows,
		saveColumnVisibility,
		sortRows,
		toggleSort,
		type SortSpec,
	} from '$lib/dataTable';

	export interface DataTableColumn<Row = any> {
		key: string;
		label: string;
		sortable?: boolean;
		sortKey?: string;
		sortValue?: (row: Row) => unknown;
		render?: (value: any, row: Row) => string;
		cell?: Snippet<[Row, any]>;
		header?: Snippet;
		optional?: boolean;
		defaultVisible?: boolean;
		align?: 'left' | 'right' | 'center';
		headerClass?: string;
		cellClass?: string;
	}

	interface Props {
		data: PagedResult<T> | T[];
		columns: DataTableColumn<T>[];
		onRowClick?: (row: T) => void;
		loading?: boolean;
		sorts?: SortSpec[];
		onSortChange?: (sorts: SortSpec[]) => void;
		onPageChange?: (page: number) => void;
		itemsPerPage?: number;
		tableId?: string;
		rowKey?: (row: T, index: number) => string | number;
		emptyMessage?: string;
		showPagination?: boolean;
		selectable?: boolean;
		selectedKeys?: Array<string | number>;
		onSelectionChange?: (keys: Array<string | number>) => void;
		toolbar?: Snippet;
	}

	let {
		data,
		columns,
		onRowClick,
		loading = false,
		sorts: controlledSorts,
		onSortChange,
		onPageChange,
		itemsPerPage = 25,
		tableId,
		rowKey,
		emptyMessage = 'No records found.',
		showPagination = true,
		selectable = false,
		selectedKeys = [],
		onSelectionChange,
		toolbar,
	}: Props = $props();

	let internalSorts = $state<SortSpec[]>([]);
	let internalPage = $state(1);
	let columnMenuOpen = $state(false);
	let columnButtonEl = $state<HTMLElement | null>(null);
	let columnVisibility = $state<Record<string, boolean>>({});

	$effect(() => {
		columnVisibility = loadColumnVisibility(tableId);
	});

	const activeSorts = $derived(controlledSorts !== undefined ? controlledSorts : internalSorts);
	const optionalColumns = $derived(columns.filter((c) => c.optional));

	const visibleColumns = $derived(
		columns.filter((col) => {
			if (!col.optional) return true;
			if (Object.hasOwn(columnVisibility, col.key)) {
				return Boolean(columnVisibility[col.key]);
			}
			return col.defaultVisible ?? false;
		}),
	);

	const isServerPaged = $derived(!Array.isArray(data) && Boolean(onPageChange));
	const rawMembers = $derived<T[]>(
		Array.isArray(data) ? data : ((data as PagedResult<T>)?.members ?? []),
	);

	$effect(() => {
		void rawMembers;
		if (!isServerPaged) {
			internalPage = 1;
		}
	});

	const sortedMembers = $derived<T[]>(
		onSortChange ? rawMembers : sortRows(rawMembers, activeSorts, columns),
	);

	const clientPage = $derived(paginateRows(sortedMembers, internalPage, itemsPerPage));

	const displayItems = $derived<T[]>(isServerPaged ? sortedMembers : clientPage.items);
	const totalItems = $derived(
		isServerPaged ? ((data as PagedResult<T>)?.totalItems ?? sortedMembers.length) : clientPage.totalItems,
	);
	const effectivePerPage = $derived(
		isServerPaged
			? Math.max(1, (data as PagedResult<T>)?.itemsPerPage || itemsPerPage || 25)
			: clientPage.itemsPerPage,
	);
	const currentPage = $derived(
		isServerPaged ? Math.max(1, (data as PagedResult<T>)?.currentPage || 1) : clientPage.currentPage,
	);
	const totalPages = $derived(Math.max(1, Math.ceil(totalItems / effectivePerPage)));

	function getSortSpec(col: DataTableColumn<T>): { spec: SortSpec; index: number } | null {
		const sortKey = col.sortKey ?? col.key;
		const index = activeSorts.findIndex((s) => s.key === sortKey);
		return index === -1 ? null : { spec: activeSorts[index], index };
	}

	function applyHeaderSort(col: DataTableColumn<T>, shiftKey: boolean) {
		if (col.header || col.sortable === false) return;
		const sortKey = col.sortKey ?? col.key;
		const next = toggleSort(activeSorts, sortKey, shiftKey);
		if (onSortChange) {
			if (!isServerPaged) {
				internalPage = 1;
			}
			onSortChange(next);
		} else {
			internalSorts = next;
			internalPage = 1;
		}
	}

	function handleHeaderClick(col: DataTableColumn<T>, event: MouseEvent) {
		applyHeaderSort(col, event.shiftKey);
	}

	function handleHeaderKeydown(col: DataTableColumn<T>, event: KeyboardEvent) {
		if (event.key === 'Enter' || event.key === ' ') {
			event.preventDefault();
			applyHeaderSort(col, event.shiftKey);
		}
	}

	function handlePageChange(page: number) {
		if (onPageChange) {
			onPageChange(page);
		} else {
			internalPage = page;
		}
	}

	function toggleOptionalColumn(key: string) {
		const current = Object.hasOwn(columnVisibility, key)
			? Boolean(columnVisibility[key])
			: Boolean(columns.find((c) => c.key === key)?.defaultVisible);
		const next = { ...columnVisibility, [key]: !current };
		columnVisibility = next;
		saveColumnVisibility(tableId, next);
	}

	function handleRowClick(row: T, event: MouseEvent) {
		if (!onRowClick) return;
		const target = event.target as HTMLElement | null;
		if (target?.closest('button, a, input, select, textarea, label, [role="button"]')) {
			return;
		}
		onRowClick(row);
	}

	function getCellValue(row: T, column: DataTableColumn<T>): string {
		const value = row[column.key];
		if (column.render) {
			return column.render(value, row);
		}
		if (value === null || value === undefined) return '';
		if (typeof value === 'object') return JSON.stringify(value);
		return String(value);
	}

	function getSelectionKey(row: T, index: number): string | number {
		if (rowKey) return rowKey(row, index);
		if (row?.id !== null && row?.id !== undefined && row?.id !== '') return row.id;
		return index;
	}

	const selectedKeySet = $derived(new Set(selectedKeys));

	const allVisibleSelected = $derived(
		selectable && displayItems.length > 0 && displayItems.every((r, i) => selectedKeySet.has(getSelectionKey(r, i))),
	);

	const someVisibleSelected = $derived(
		selectable && !allVisibleSelected && displayItems.some((r, i) => selectedKeySet.has(getSelectionKey(r, i))),
	);

	function toggleSelectAllVisible() {
		if (!onSelectionChange) return;
		const visibleKeys = displayItems.map((r, i) => getSelectionKey(r, i));
		const visibleSet = new Set(visibleKeys);
		if (allVisibleSelected) {
			onSelectionChange(selectedKeys.filter((k) => !visibleSet.has(k)));
		} else {
			const next = [...selectedKeys];
			for (const k of visibleKeys) {
				if (!selectedKeySet.has(k)) next.push(k);
			}
			onSelectionChange(next);
		}
	}

	function toggleSelectRow(key: string | number) {
		if (!onSelectionChange) return;
		if (selectedKeySet.has(key)) {
			onSelectionChange(selectedKeys.filter((k) => k !== key));
		} else {
			onSelectionChange([...selectedKeys, key]);
		}
	}

	function alignClass(align?: 'left' | 'right' | 'center'): string {
		if (align === 'right') return 'text-right';
		if (align === 'center') return 'text-center';
		return 'text-left';
	}
</script>

{#if loading}
	<div class="text-center py-8 text-text-muted">Loading…</div>
{:else}
	{#if toolbar || optionalColumns.length > 0}
		<div class="mb-2 flex flex-wrap items-center justify-between gap-2">
			<div class="flex flex-wrap items-center gap-2">
				{#if toolbar}
					{@render toolbar()}
				{/if}
			</div>
			{#if optionalColumns.length > 0}
				<button
					type="button"
					bind:this={columnButtonEl}
					class="admin-btn admin-btn-secondary admin-btn-sm"
					aria-haspopup="true"
					aria-expanded={columnMenuOpen}
					onclick={() => (columnMenuOpen = !columnMenuOpen)}
				>
					<Icon name="columns" size={14} />
					Columns
				</button>
				<Popover
					anchor={columnButtonEl}
					open={columnMenuOpen}
					placement="bottom"
					onclose={() => (columnMenuOpen = false)}
				>
					<div class="min-w-44 rounded-lg border border-border bg-surface p-2 shadow-lg space-y-1" role="dialog" aria-label="Optional columns">
						<p class="px-2 py-1 text-xs font-medium text-text-muted">Optional columns</p>
						{#each optionalColumns as col (col.key)}
							{@const checked = Object.hasOwn(columnVisibility, col.key) ? Boolean(columnVisibility[col.key]) : Boolean(col.defaultVisible)}
							<label class="flex items-center gap-2 rounded px-2 py-1 text-sm hover:bg-surface-hover cursor-pointer">
								<input
									type="checkbox"
									{checked}
									onchange={() => toggleOptionalColumn(col.key)}
								/>
								<span>{col.label}</span>
							</label>
						{/each}
					</div>
				</Popover>
			{/if}
		</div>
	{/if}

	<div class="overflow-x-auto rounded-lg border border-border">
		<table class="admin-table min-w-full divide-y divide-border">
			<thead>
				<tr>
					{#if selectable}
						<th class="w-10 text-center">
							<input
								type="checkbox"
								aria-label="Select all visible rows"
								checked={allVisibleSelected}
								indeterminate={someVisibleSelected}
								onchange={toggleSelectAllVisible}
							/>
						</th>
					{/if}
					{#each visibleColumns as column (column.key)}
						{@const isSortable = !column.header && column.sortable !== false}
						{@const sortInfo = isSortable ? getSortSpec(column) : null}
						{@const ariaSort = !isSortable ? undefined : sortInfo?.index === 0 ? (sortInfo.spec.direction === 'asc' ? 'ascending' : 'descending') : 'none'}
						<th
							aria-sort={ariaSort}
							class="{alignClass(column.align)} {column.headerClass ?? ''}"
						>
							{#if column.header}
								{@render column.header()}
							{:else if isSortable}
								<button
									type="button"
									class="inline-flex items-center gap-1 font-medium text-inherit hover:text-primary cursor-pointer select-none"
									title="Click to sort; Shift+click to add secondary sort"
									onclick={(e) => handleHeaderClick(column, e)}
									onkeydown={(e) => handleHeaderKeydown(column, e)}
								>
									<span>{column.label}</span>
									{#if sortInfo}
										<span aria-hidden="true" class="inline-flex items-center gap-1">
											<Icon
												name={sortInfo.spec.direction === 'asc' ? 'arrow-up' : 'arrow-down'}
												size={14}
											/>
											{#if activeSorts.length > 1}
												<span class="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-primary/15 px-1 text-[10px] font-semibold text-primary">
													{sortInfo.index + 1}
												</span>
											{/if}
										</span>
										<span class="sr-only">
											sorted {sortInfo.spec.direction === 'asc' ? 'ascending' : 'descending'}{activeSorts.length > 1 ? `, priority ${sortInfo.index + 1}` : ''}
										</span>
									{:else}
										<span aria-hidden="true">
											<Icon name="arrow-up-down" size={14} class="opacity-35" />
										</span>
									{/if}
								</button>
							{:else}
								{column.label}
							{/if}
						</th>
					{/each}
				</tr>
			</thead>
			<tbody class="divide-y divide-border">
				{#if displayItems.length === 0}
					<tr>
						<td colspan={Math.max(1, visibleColumns.length + (selectable ? 1 : 0))} class="py-8 text-center text-text-muted">
							{emptyMessage}
						</td>
					</tr>
				{:else}
					{#each displayItems as row, i (rowKey ? rowKey(row, i) : (row?.id !== null && row?.id !== undefined && row?.id !== '' ? `id:${row.id}` : `idx:${i}`))}
						{@const selKey = getSelectionKey(row, i)}
						<tr
							class="hover:bg-surface-hover transition-colors {onRowClick ? 'cursor-pointer' : ''}"
							onclick={(e) => handleRowClick(row, e)}
						>
							{#if selectable}
								<td class="w-10 text-center">
									<input
										type="checkbox"
										aria-label={`Select row ${selKey}`}
										checked={selectedKeySet.has(selKey)}
										onchange={() => toggleSelectRow(selKey)}
									/>
								</td>
							{/if}
							{#each visibleColumns as column (column.key)}
								<td class="{alignClass(column.align)} {column.cellClass ?? ''}">
									{#if column.cell}
										{@render column.cell(row, row[column.key])}
									{:else}
										{getCellValue(row, column)}
									{/if}
								</td>
							{/each}
						</tr>
					{/each}
				{/if}
			</tbody>
		</table>
	</div>

	{#if showPagination}
		<Pagination
			{currentPage}
			{totalPages}
			{totalItems}
			itemsPerPage={effectivePerPage}
			onPageChange={handlePageChange}
		/>
	{/if}
{/if}
