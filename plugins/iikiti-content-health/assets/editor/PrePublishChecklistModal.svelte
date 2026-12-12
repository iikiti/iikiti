<script>
	let {
		findings = [],
		strict = false,
		mode = 'prepublish',
		onSelectBlock = () => {},
		onProceed = () => {},
		onCancel = () => {},
	} = $props();

	const errors = $derived(findings.filter((f) => f.severity === 'error'));
	const warnings = $derived(findings.filter((f) => f.severity !== 'error'));
	const blocked = $derived(strict && errors.length > 0);
</script>

<svelte:window onkeydown={(e) => { if (e.key === 'Escape') onCancel(); }} />

<div class="iikiti-ch-backdrop" role="presentation" onclick={(e) => { if (e.target === e.currentTarget) onCancel(); }}>
	<div class="iikiti-ch-modal" role="dialog" aria-modal="true" aria-labelledby="iikiti-ch-title">
		<header class="iikiti-ch-header">
			<h2 id="iikiti-ch-title">Content Health — WCAG 2.2 AA Check</h2>
			<button type="button" class="iikiti-ch-close" aria-label="Close" onclick={onCancel}>×</button>
		</header>

		<div class="iikiti-ch-body">
			{#if findings.length === 0}
				<p class="iikiti-ch-pass">All pre-publish WCAG 2.2 AA checks passed.</p>
			{:else}
				<div class="iikiti-ch-summary">
					<span class="iikiti-ch-pill iikiti-ch-pill--error">{errors.length} Error{errors.length === 1 ? '' : 's'}</span>
					<span class="iikiti-ch-pill iikiti-ch-pill--warn">{warnings.length} Warning{warnings.length === 1 ? '' : 's'}</span>
				</div>

				{#if blocked}
					<p class="iikiti-ch-strict-note">Strict WCAG mode is enabled for this site. Resolve all errors before publishing.</p>
				{/if}

				<ul class="iikiti-ch-list">
					{#each findings as finding}
						<li class="iikiti-ch-item iikiti-ch-item--{finding.severity}">
							<div class="iikiti-ch-item-meta">
								<span class="iikiti-ch-tag">{finding.severity.toUpperCase()}</span>
								{#if finding.criterion}
									<span class="iikiti-ch-criterion">WCAG {finding.criterion}</span>
								{/if}
							</div>
							<p class="iikiti-ch-msg">{finding.message}</p>
							{#if finding.blockId}
								<button type="button" class="iikiti-ch-jump" onclick={() => onSelectBlock(finding.blockId)}>
									Jump to block
								</button>
							{/if}
						</li>
					{/each}
				</ul>
			{/if}
		</div>

		<footer class="iikiti-ch-footer">
			<button type="button" class="iikiti-ch-btn iikiti-ch-btn--secondary" onclick={onCancel}>
				{mode === 'prepublish' ? 'Fix Issues' : 'Close'}
			</button>
			{#if mode === 'prepublish' && !blocked}
				<button type="button" class="iikiti-ch-btn iikiti-ch-btn--primary" onclick={onProceed}>
					{errors.length > 0 ? 'Publish Anyway' : 'Continue Publishing'}
				</button>
			{/if}
		</footer>
	</div>
</div>

<style>
	.iikiti-ch-backdrop { position: fixed; inset: 0; background: rgba(0, 0, 0, 0.55); z-index: 10050; display: flex; align-items: center; justify-content: center; padding: 1rem; }
	.iikiti-ch-modal { background: var(--ik-panel-bg, #fff); color: var(--ik-panel-text, #111827); border: 1px solid var(--ik-panel-border, #e5e7eb); border-radius: 10px; max-width: 560px; width: 100%; max-height: 80vh; display: flex; flex-direction: column; box-shadow: 0 20px 40px rgba(0, 0, 0, 0.25); }
	.iikiti-ch-header { display: flex; align-items: center; justify-content: space-between; padding: 0.9rem 1.1rem; border-bottom: 1px solid var(--ik-panel-border, #e5e7eb); }
	.iikiti-ch-header h2 { margin: 0; font-size: 1rem; font-weight: 600; }
	.iikiti-ch-close { background: none; border: none; font-size: 1.4rem; cursor: pointer; color: inherit; line-height: 1; }
	.iikiti-ch-body { padding: 1rem 1.1rem; overflow-y: auto; flex: 1; }
	.iikiti-ch-pass { color: var(--iikiti-success, #15803d); font-weight: 500; margin: 0; }
	.iikiti-ch-summary { display: flex; gap: 0.5rem; margin-bottom: 0.75rem; }
	.iikiti-ch-pill { font-size: 0.75rem; font-weight: 600; padding: 0.2rem 0.55rem; border-radius: 999px; }
	.iikiti-ch-pill--error { background: rgba(220, 38, 38, 0.14); color: #b91c1c; }
	.iikiti-ch-pill--warn { background: rgba(217, 119, 6, 0.14); color: #b45309; }
	.iikiti-ch-strict-note { font-size: 0.85rem; color: #b91c1c; margin: 0 0 0.75rem; }
	.iikiti-ch-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 0.6rem; }
	.iikiti-ch-item { padding: 0.65rem 0.75rem; border-radius: 6px; border: 1px solid var(--ik-panel-border, #e5e7eb); }
	.iikiti-ch-item--error { border-left: 3px solid #dc2626; }
	.iikiti-ch-item--warning { border-left: 3px solid #d97706; }
	.iikiti-ch-item-meta { display: flex; gap: 0.5rem; font-size: 0.72rem; font-weight: 600; opacity: 0.8; margin-bottom: 0.25rem; }
	.iikiti-ch-msg { margin: 0 0 0.35rem; font-size: 0.88rem; }
	.iikiti-ch-jump { background: none; border: none; padding: 0; color: var(--ik-accent, #2563eb); font-size: 0.8rem; cursor: pointer; text-decoration: underline; }
	.iikiti-ch-footer { display: flex; justify-content: flex-end; gap: 0.5rem; padding: 0.85rem 1.1rem; border-top: 1px solid var(--ik-panel-border, #e5e7eb); }
	.iikiti-ch-btn { padding: 0.45rem 0.9rem; border-radius: 6px; font-size: 0.85rem; font-weight: 500; cursor: pointer; border: 1px solid transparent; }
	.iikiti-ch-btn--secondary { background: transparent; border-color: var(--ik-panel-border, #d1d5db); color: inherit; }
	.iikiti-ch-btn--primary { background: var(--ik-accent, #2563eb); color: #fff; }
</style>
