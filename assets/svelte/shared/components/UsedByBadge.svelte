<script lang="ts">
	let {
		usedByCount = 0,
		brokenCount = 0,
		onclick,
		onBrokenClick,
	}: {
		usedByCount?: number;
		brokenCount?: number;
		onclick?: () => void;
		onBrokenClick?: () => void;
	} = $props();
</script>

<div class="inline-flex items-center gap-1.5">
	{#if onclick}
		<button
			type="button"
			class="inline-flex items-center rounded-full border border-border bg-surface px-2 py-0.5 text-xs font-medium hover:bg-surface-muted"
			{onclick}
			aria-label={`Used by ${usedByCount} entities`}
		>
			Used by {usedByCount}
		</button>
	{:else}
		<span class="inline-flex items-center rounded-full border border-border bg-surface px-2 py-0.5 text-xs font-medium">
			Used by {usedByCount}
		</span>
	{/if}
	{#if brokenCount > 0}
		{#if onBrokenClick || onclick}
			<button
				type="button"
				class="inline-flex items-center rounded-full border border-warning/50 bg-warning-subtle px-2 py-0.5 text-xs font-medium text-warning-dark"
				onclick={onBrokenClick ?? onclick}
				aria-label={`${brokenCount} broken outgoing references`}
			>
				{brokenCount} broken
			</button>
		{:else}
			<span class="inline-flex items-center rounded-full border border-warning/50 bg-warning-subtle px-2 py-0.5 text-xs font-medium text-warning-dark">
				{brokenCount} broken
			</span>
		{/if}
	{/if}
</div>
