<script lang="ts">
	let {
		pipelineId,
		name,
		executionMode = 'async',
		locked = false,
	}: {
		pipelineId: number;
		name: string;
		executionMode?: string;
		locked?: boolean;
	} = $props();
</script>

<div class="flex items-center justify-between rounded-md border border-border bg-surface px-3 py-2 text-sm">
	<div>
		<div class="font-medium">{name}</div>
		<div class="text-xs text-text-muted">Mode: {executionMode}{locked ? ' · Locked' : ''}</div>
	</div>
	<a
		href={`#/pipelines?id=${pipelineId}`}
		class="px-2.5 py-1 rounded text-xs font-medium bg-accent text-white hover:opacity-90"
	>
		Edit Pipeline
	</a>
</div>
