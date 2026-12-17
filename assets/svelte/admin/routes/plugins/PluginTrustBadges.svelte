<script lang="ts">
	interface Props {
		kind?: string;
		state?: string;
		source?: string;
		builtIn?: boolean;
		verifiedSignature?: boolean;
	}

	let {
		kind = 'plugin',
		state = 'published',
		source = 'manual',
		builtIn = false,
		verifiedSignature = false,
	}: Props = $props();

	const stateClasses = $derived.by(() => {
		switch (state) {
			case 'published':
				return 'bg-success-subtle text-success';
			case 'testing':
			case 'development':
				return 'bg-warning-subtle text-warning';
			case 'rejected':
				return 'bg-danger-subtle text-danger';
			default:
				return 'bg-surface-muted text-text-muted';
		}
	});
</script>

<div class="flex flex-wrap items-center gap-1.5 text-xs">
	<span class="px-2 py-0.5 rounded-full font-medium bg-surface-muted text-text">
		{kind === 'theme' ? 'Theme' : 'Plugin'}
	</span>
	{#if builtIn}
		<span class="px-2 py-0.5 rounded-full font-medium bg-primary-subtle text-primary">Core Bundled</span>
	{:else if verifiedSignature}
		<span class="px-2 py-0.5 rounded-full font-medium bg-success-subtle text-success">Ed25519 Verified</span>
	{:else if source === 'manual'}
		<span class="px-2 py-0.5 rounded-full font-medium bg-warning-subtle text-warning">Manual</span>
	{/if}
	<span class="px-2 py-0.5 rounded-full font-medium {stateClasses}">
		{state.replace('_', ' ')}
	</span>
</div>
