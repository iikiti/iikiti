<script lang="ts">
	import type { Snippet } from 'svelte';

	let {
		node,
		widgetClass,
		elementId = '',
		childBlocks,
	}: {
		node: { type: string; content?: Record<string, unknown> };
		widgetClass: string;
		elementId?: string;
		childBlocks?: Snippet;
	} = $props();
</script>

{#if node.type === 'form'}
	<form class="{widgetClass} iikiti-form-preview" id={elementId || undefined} data-block-children onsubmit={(event) => event.preventDefault()}>
		{#if node.content?.submissionMode === 'content_intake'}
			<div role="note" class="iikiti-form-intake-warning">
				This form is in <strong>Content Intake</strong> mode and creates draft Custom Content entries. Use the <strong>Directory Submission Form</strong> block instead.
			</div>
		{/if}
		{@render childBlocks?.()}
	</form>
{:else if node.type === 'fieldset'}
	<fieldset class="{widgetClass} iikiti-fieldset-preview" id={elementId || undefined} data-block-children>
		{@render childBlocks?.()}
	</fieldset>
{/if}

<style>
	.iikiti-form-intake-warning {
		border-left: 4px solid var(--ik-accent, #2563eb);
		background: var(--ik-panel-bg, #eff6ff);
		color: var(--ik-panel-text, #1e3a8a);
		padding: 0.75rem 1rem;
		border-radius: 0.25rem;
		margin-bottom: 0.75rem;
		font-size: 0.875rem;
	}
</style>
