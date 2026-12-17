<script lang="ts">
	import Icon from './Icon.svelte';
	import { getPaginationWindow } from '$lib/dataTable';

	interface Props {
		currentPage?: number;
		totalPages?: number;
		totalItems?: number;
		itemsPerPage?: number;
		onPageChange?: (page: number) => void;
	}

	let {
		currentPage = 1,
		totalPages = 1,
		totalItems = 0,
		itemsPerPage = 25,
		onPageChange,
	}: Props = $props();

	const safePerPage = $derived(Math.max(1, itemsPerPage || 25));
	const safeTotalPages = $derived(Math.max(1, totalPages || 1));
	const safeCurrentPage = $derived(Math.max(1, Math.min(currentPage || 1, safeTotalPages)));
	const startItem = $derived((safeCurrentPage - 1) * safePerPage + 1);
	const endItem = $derived(Math.min(safeCurrentPage * safePerPage, totalItems));
	const pageWindow = $derived(getPaginationWindow(safeCurrentPage, safeTotalPages));

	function gotoPage(page: number) {
		const clamped = Math.max(1, Math.min(page, safeTotalPages));
		if (clamped !== safeCurrentPage) {
			onPageChange?.(clamped);
		}
	}
</script>

{#if totalItems > 0}
	<div class="flex flex-wrap items-center justify-between gap-2 mt-4">
		<div class="text-sm text-text-muted">
			Showing {startItem}–{endItem} of {totalItems} items
		</div>
		{#if safeTotalPages > 1}
			<nav class="flex items-center gap-1" aria-label="Pagination">
				<button
					type="button"
					class="admin-btn admin-btn-secondary admin-btn-sm"
					disabled={currentPage <= 1}
					onclick={() => gotoPage(currentPage - 1)}
				>
					<Icon name="chevron-left" size={16} />
					Prev
				</button>
				{#each pageWindow as entry, idx (`${entry}-${idx}`)}
					{#if entry === 'ellipsis'}
						<span class="px-2 text-sm text-text-muted" aria-hidden="true">…</span>
					{:else}
						<button
							type="button"
							class="admin-btn admin-btn-sm"
							class:admin-btn-primary={entry === currentPage}
							class:admin-btn-secondary={entry !== currentPage}
							aria-current={entry === currentPage ? 'page' : undefined}
							onclick={() => gotoPage(entry)}
						>{entry}</button>
					{/if}
				{/each}
				<button
					type="button"
					class="admin-btn admin-btn-secondary admin-btn-sm"
					disabled={currentPage >= safeTotalPages}
					onclick={() => gotoPage(currentPage + 1)}
				>
					Next
					<Icon name="chevron-right" size={16} />
				</button>
			</nav>
		{/if}
	</div>
{/if}
