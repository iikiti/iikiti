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

	const isExternal = $derived(
		source === 'external_git' || source === 'external_archive' || state === 'unverified_external',
	);

	const stateLabel = $derived(
		state.replaceAll('_', ' ').replace(/\b\w/g, (ch) => ch.toUpperCase()),
	);

	const stateClasses = $derived.by(() => {
		switch (state) {
			case 'published':
				return 'bg-success-subtle text-success';
			case 'testing':
			case 'development':
				return 'bg-warning-subtle text-warning';
			case 'rejected':
			case 'unverified_external':
				return 'bg-danger-subtle text-text border border-danger/40';
			default:
				return 'bg-surface-hover text-text-muted';
		}
	});
</script>

<div class="flex flex-wrap items-center gap-1.5 text-xs">
	<span class="px-2 py-0.5 rounded-full font-medium bg-surface-hover text-text">
		{kind === 'theme' ? 'Theme' : 'Plugin'}
	</span>
	{#if builtIn}
		<span class="px-2 py-0.5 rounded-full font-medium bg-surface-hover text-text border border-border">
			Core Bundled
		</span>
	{:else if isExternal}
		<span class="px-2 py-0.5 rounded-full font-medium bg-danger-subtle text-text border border-danger">
			Unmonitored External ({source === 'external_git' ? 'Git' : source === 'external_archive' ? 'ZIP' : 'External'})
		</span>
	{:else if verifiedSignature}
		<span class="px-2 py-0.5 rounded-full font-medium bg-success-subtle text-success">
			Ed25519 Verified
		</span>
	{:else if source === 'manual'}
		<span class="px-2 py-0.5 rounded-full font-medium bg-warning-subtle text-warning">
			Manual
		</span>
	{/if}
	{#if !isExternal}
		<span class="px-2 py-0.5 rounded-full font-medium {stateClasses}">
			{stateLabel}
		</span>
	{/if}
</div>
