<script>
	import { onMount } from 'svelte';

	let {
		threads = [],
		blocking = false,
		onJump = undefined,
		onProceed = undefined,
		onCancel = undefined,
	} = $props();

	let dialogEl = $state(null);

	onMount(() => {
		if (dialogEl && typeof dialogEl.showModal === 'function' && !dialogEl.open) {
			dialogEl.showModal();
		}
	});
</script>

<dialog
	bind:this={dialogEl}
	class="iikiti-ec-modal"
	aria-labelledby="iikiti-ec-modal-title"
	aria-describedby="iikiti-ec-modal-desc"
	oncancel={(event) => {
		event.preventDefault();
		onCancel?.();
	}}
>
	<h2 id="iikiti-ec-modal-title">
		{blocking ? 'Unresolved editorial review threads block publishing' : 'Unresolved editorial review threads'}
	</h2>
	<p id="iikiti-ec-modal-desc">
		{threads.length} open review thread{threads.length === 1 ? '' : 's'} remain on this content.
		{blocking ? 'Resolve all open threads before approving or publishing.' : 'You can review them now or proceed anyway.'}
	</p>
	<ul class="iikiti-ec-modal__list">
		{#each threads as thread (thread.id)}
			{@const label = thread.blockLabelSnapshot || (thread.blockId ? `Block ${thread.blockId}` : 'Document comment')}
			<li>
				<span>{label}</span>
				{#if thread.blockId}
					<button
						type="button"
						aria-label={`Jump to ${label}`}
						onclick={() => onJump?.(thread.blockId)}
					>Jump to block</button>
				{/if}
			</li>
		{/each}
	</ul>
	<div class="iikiti-ec-modal__actions">
		<button type="button" onclick={() => onCancel?.()}>Cancel &amp; review</button>
		{#if !blocking}
			<button type="button" class="primary" onclick={() => onProceed?.()}>Proceed anyway</button>
		{/if}
	</div>
</dialog>

<style>
	.iikiti-ec-modal {
		width: min(460px, calc(100vw - 32px));
		padding: 20px;
		border: 1px solid var(--ik-panel-border, #d1d5db);
		border-radius: 10px;
		background: var(--ik-panel-bg, #fff);
		color: var(--ik-panel-text, #111827);
		box-shadow: 0 20px 40px rgba(0, 0, 0, 0.25);
	}
	.iikiti-ec-modal::backdrop {
		background: rgba(15, 23, 42, 0.55);
	}
	.iikiti-ec-modal h2 { margin: 0 0 8px; font-size: 1.05rem; }
	.iikiti-ec-modal p { margin: 0 0 12px; font-size: 0.9rem; color: var(--ik-panel-text-muted, #4b5563); }
	.iikiti-ec-modal__list { margin: 0 0 14px; padding: 0; list-style: none; max-height: 220px; overflow-y: auto; display: flex; flex-direction: column; gap: 6px; }
	.iikiti-ec-modal__list li {
		display: flex; justify-content: space-between; align-items: center; gap: 8px;
		padding: 6px 8px; border: 1px solid var(--ik-panel-border, #e5e7eb); border-radius: 6px; font-size: 0.85rem;
	}
	.iikiti-ec-modal__actions { display: flex; justify-content: flex-end; gap: 8px; }
	button {
		min-height: 30px; padding: 6px 12px; border: 1px solid var(--ik-panel-border, #d1d5db);
		border-radius: 6px; background: var(--ik-panel-bg, #fff); color: var(--ik-panel-text, #111827); cursor: pointer;
	}
	button.primary { background: var(--ik-accent, #2563eb); border-color: var(--ik-accent, #2563eb); color: #fff; }
	button:focus-visible { outline: 2px solid var(--ik-accent, #2563eb); outline-offset: 2px; }
</style>
