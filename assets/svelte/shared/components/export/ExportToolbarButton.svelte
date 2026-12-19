<script lang="ts">
	import ExportModal from './ExportModal.svelte';
	import type { ExportApiLike } from '../../lib/exportClient';

	interface Props {
		datasetKey: string;
		selectedIds?: number[];
		api?: ExportApiLike;
		label?: string;
		className?: string;
	}

	let {
		datasetKey,
		selectedIds = [],
		api,
		label = 'Export',
		className = 'rounded border border-border bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-hover',
	}: Props = $props();

	let open = $state(false);
</script>

<button type="button" class={className} onclick={() => (open = true)}>
	{selectedIds.length > 0 ? `${label} (${selectedIds.length})` : label}
</button>

<ExportModal {open} {datasetKey} {selectedIds} {api} onClose={() => (open = false)} />
