<script lang="ts">
	import NodeGraphCanvas from '../../../shared/components/NodeGraphCanvas.svelte';
	import type { CatalogEntry, PipelineGraphData, SocketTypeDescriptor } from './types';

	let {
		graph = $bindable<PipelineGraphData>(),
		catalogByKey,
		socketTypes,
		editable = true,
		selectedNodeId = $bindable<string | null>(null),
		runStepStatus = {},
		onMutate,
	}: {
		graph: PipelineGraphData;
		catalogByKey: Record<string, CatalogEntry>;
		socketTypes: Record<string, SocketTypeDescriptor>;
		editable?: boolean;
		selectedNodeId?: string | null;
		runStepStatus?: Record<string, string>;
		onMutate?: () => void;
	} = $props();
</script>

<NodeGraphCanvas
	bind:graph
	{catalogByKey}
	{socketTypes}
	{editable}
	bind:selectedNodeId
	{runStepStatus}
	ariaLabel="Visual Pipeline Node Graph Canvas"
	{onMutate}
/>
