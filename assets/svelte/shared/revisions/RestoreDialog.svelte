<script lang="ts">
	interface Props {
		open: boolean;
		revisionNumber: number | null;
		supportsBlocks?: boolean;
		canPublish?: boolean;
		busy?: boolean;
		onConfirm: (opts: { scope: 'both' | 'blocks' | 'settings'; note: string; publish: boolean }) => void;
		onCancel: () => void;
	}

	let {
		open,
		revisionNumber,
		supportsBlocks = true,
		canPublish = false,
		busy = false,
		onConfirm,
		onCancel,
	}: Props = $props();

	let scope = $state<'both' | 'blocks' | 'settings'>('both');
	let note = $state('');

	$effect(() => {
		if (open) {
			scope = supportsBlocks ? 'both' : 'settings';
			note = '';
		}
	});
</script>

{#if open && revisionNumber !== null}
	<div class="ik-rev-modal-backdrop" role="presentation">
		<div class="ik-rev-modal" role="dialog" aria-modal="true" aria-labelledby="ik-restore-title">
			<h3 id="ik-restore-title">Restore revision #{revisionNumber}</h3>
			<p class="ik-rev-modal__desc">Restoring writes a new draft revision and never modifies older history.</p>

			<label class="ik-rev-field">
				<span>Scope</span>
				<select bind:value={scope} disabled={busy}>
					{#if supportsBlocks}
						<option value="both">Blocks and settings</option>
						<option value="blocks">Blocks only</option>
					{/if}
					<option value="settings">Settings only</option>
				</select>
			</label>

			<label class="ik-rev-field">
				<span>Change note (optional)</span>
				<input type="text" maxlength="1000" bind:value={note} placeholder="Reason for restoring" disabled={busy} />
			</label>

			<div class="ik-rev-modal__actions">
				<button type="button" onclick={onCancel} disabled={busy}>Cancel</button>
				<button type="button" onclick={() => onConfirm({ scope, note, publish: false })} disabled={busy}>
					Restore to draft
				</button>
				{#if canPublish}
					<button
						type="button"
						class="is-primary"
						onclick={() => onConfirm({ scope, note, publish: true })}
						disabled={busy}
					>
						Restore & publish
					</button>
				{/if}
			</div>
		</div>
	</div>
{/if}

<style>
	.ik-rev-modal-backdrop {
		position: fixed;
		inset: 0;
		z-index: var(--ik-z-modal, 1200);
		background: rgba(15, 23, 42, 0.55);
		display: flex;
		align-items: center;
		justify-content: center;
		padding: 16px;
	}
	.ik-rev-modal {
		width: min(460px, 100%);
		background: var(--ik-panel-bg, #ffffff);
		color: var(--ik-panel-text, #111827);
		border: 1px solid var(--ik-panel-border, #e2e8f0);
		border-radius: 10px;
		padding: 20px;
		display: flex;
		flex-direction: column;
		gap: 12px;
	}
	.ik-rev-modal__desc {
		margin: 0;
		font-size: 0.9rem;
		color: var(--ik-panel-text-muted, #64748b);
	}
	.ik-rev-field {
		display: flex;
		flex-direction: column;
		gap: 4px;
		font-size: 0.85rem;
	}
	.ik-rev-field select,
	.ik-rev-field input {
		padding: 8px 10px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #cbd5e1);
		background: inherit;
		color: inherit;
	}
	.ik-rev-modal__actions {
		display: flex;
		justify-content: flex-end;
		gap: 8px;
		margin-top: 6px;
	}
	.ik-rev-modal__actions button {
		padding: 8px 12px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #cbd5e1);
		background: transparent;
		color: inherit;
		cursor: pointer;
	}
	.ik-rev-modal__actions button.is-primary {
		background: var(--ik-accent, #a6613c);
		border-color: var(--ik-accent, #a6613c);
		color: #fff;
	}
</style>
