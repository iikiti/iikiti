<script lang="ts">
	import { computeWordDiff } from './diffHelpers.js';

	interface BlockChange {
		kind: string;
		region: string;
		blockId: string;
		blockType: string;
		path?: string;
		from?: unknown;
		to?: unknown;
		fromPlain?: string | null;
		toPlain?: string | null;
	}

	interface SettingsChange {
		kind: string;
		path: string;
		from?: unknown;
		to?: unknown;
		fromPlain?: string | null;
		toPlain?: string | null;
	}

	interface Props {
		diff: {
			blocks: BlockChange[];
			settings: SettingsChange[];
			truncated: boolean;
			totalChanges: number;
		} | null;
		fromLabel?: string;
		toLabel?: string;
		fromPreviewHtml?: string | null;
		toPreviewHtml?: string | null;
		loadingPreview?: boolean;
		onLoadPreview?: () => void;
	}

	let {
		diff,
		fromLabel = 'From',
		toLabel = 'To',
		fromPreviewHtml = null,
		toPreviewHtml = null,
		loadingPreview = false,
		onLoadPreview,
	}: Props = $props();

	let mode = $state<'structured' | 'visual'>('structured');
	let wordDiffs = $state<Record<string, Array<{ value: string; added?: boolean; removed?: boolean }>>>({});

	$effect(() => {
		if (!diff) {
			wordDiffs = {};
			return;
		}
		let cancelled = false;
		(async () => {
			const next: Record<string, Array<{ value: string; added?: boolean; removed?: boolean }>> = {};
			for (let i = 0; i < diff.blocks.length; i++) {
				const b = diff.blocks[i];
				if (b.kind === 'changed' && (b.fromPlain !== null || b.toPlain !== null)) {
					next[`b:${i}`] = await computeWordDiff(b.fromPlain ?? '', b.toPlain ?? '');
				}
			}
			for (let i = 0; i < diff.settings.length; i++) {
				const s = diff.settings[i];
				if (s.kind === 'changed' && (s.fromPlain !== null || s.toPlain !== null)) {
					next[`s:${i}`] = await computeWordDiff(s.fromPlain ?? '', s.toPlain ?? '');
				}
			}
			if (!cancelled) wordDiffs = next;
		})();
		return () => {
			cancelled = true;
		};
	});

	function switchToVisual() {
		mode = 'visual';
		if (onLoadPreview && (fromPreviewHtml === null || toPreviewHtml === null)) {
			onLoadPreview();
		}
	}

	function kindGlyph(kind: string): string {
		if (kind === 'added') return '+ Added';
		if (kind === 'removed') return '− Removed';
		if (kind === 'moved') return '↕ Moved';
		return '✎ Changed';
	}
</script>

<div class="ik-rev-diff" role="region" aria-label="Revision comparison">
	<div class="ik-rev-diff__tabs" role="tablist">
		<button
			type="button"
			role="tab"
			aria-selected={mode === 'structured'}
			class:is-active={mode === 'structured'}
			onclick={() => (mode = 'structured')}
		>
			Structured diff
		</button>
		{#if onLoadPreview}
			<button
				type="button"
				role="tab"
				aria-selected={mode === 'visual'}
				class:is-active={mode === 'visual'}
				onclick={switchToVisual}
			>
				Side-by-side preview
			</button>
		{/if}
	</div>

	{#if mode === 'structured'}
		{#if !diff}
			<p class="ik-rev-diff__empty">Select two revisions to compare.</p>
		{:else}
			{#if diff.truncated}
				<p class="ik-rev-diff__warn" role="status">Showing the first {diff.totalChanges} changes (diff truncated).</p>
			{/if}

			{#if diff.blocks.length === 0 && diff.settings.length === 0}
				<p class="ik-rev-diff__empty">No differences between {fromLabel} and {toLabel}.</p>
			{/if}

			{#if diff.blocks.length > 0}
				<h4 class="ik-rev-diff__heading">Blocks ({diff.blocks.length})</h4>
				<ul class="ik-rev-diff__list">
					{#each diff.blocks as change, i (i)}
						<li class="ik-rev-diff__row ik-rev-diff__row--{change.kind}">
							<div class="ik-rev-diff__row-head">
								<span class="ik-rev-diff__kind">{kindGlyph(change.kind)}</span>
								<code>{change.region} / {change.blockType}#{change.blockId}</code>
								{#if change.path}<code>{change.path}</code>{/if}
							</div>
							{#if wordDiffs[`b:${i}`]}
								<div class="ik-rev-diff__words" aria-label="Word diff">
									{#each wordDiffs[`b:${i}`] as part, j (j)}
										{#if part.added}
											<ins>{part.value}</ins>
										{:else if part.removed}
											<del>{part.value}</del>
										{:else}
											<span>{part.value}</span>
										{/if}
									{/each}
								</div>
							{:else if change.kind === 'changed'}
								<pre class="ik-rev-diff__json">{JSON.stringify({ from: change.from, to: change.to }, null, 2)}</pre>
							{/if}
						</li>
					{/each}
				</ul>
			{/if}

			{#if diff.settings.length > 0}
				<h4 class="ik-rev-diff__heading">Settings ({diff.settings.length})</h4>
				<ul class="ik-rev-diff__list">
					{#each diff.settings as change, i (i)}
						<li class="ik-rev-diff__row ik-rev-diff__row--{change.kind}">
							<div class="ik-rev-diff__row-head">
								<span class="ik-rev-diff__kind">{kindGlyph(change.kind)}</span>
								<code>{change.path}</code>
							</div>
							{#if wordDiffs[`s:${i}`]}
								<div class="ik-rev-diff__words">
									{#each wordDiffs[`s:${i}`] as part, j (j)}
										{#if part.added}<ins>{part.value}</ins>{:else if part.removed}<del>{part.value}</del>{:else}<span>{part.value}</span>{/if}
									{/each}
								</div>
							{:else}
								<pre class="ik-rev-diff__json">{JSON.stringify({ from: change.from, to: change.to }, null, 2)}</pre>
							{/if}
						</li>
					{/each}
				</ul>
			{/if}
		{/if}
	{:else}
		{#if loadingPreview}
			<p class="ik-rev-diff__empty">Rendering previews…</p>
		{:else}
			<div class="ik-rev-preview-grid">
				<div>
					<div class="ik-rev-preview-label">{fromLabel}</div>
					<iframe class="ik-rev-preview-frame" sandbox title={fromLabel} srcdoc={fromPreviewHtml ?? ''}></iframe>
				</div>
				<div>
					<div class="ik-rev-preview-label">{toLabel}</div>
					<iframe class="ik-rev-preview-frame" sandbox title={toLabel} srcdoc={toPreviewHtml ?? ''}></iframe>
				</div>
			</div>
		{/if}
	{/if}
</div>

<style>
	.ik-rev-diff__tabs {
		display: flex;
		gap: 8px;
		margin-bottom: 12px;
	}
	.ik-rev-diff__tabs button {
		padding: 6px 12px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #cbd5e1);
		background: transparent;
		color: inherit;
		cursor: pointer;
	}
	.ik-rev-diff__tabs button.is-active {
		background: var(--ik-accent, #a6613c);
		border-color: var(--ik-accent, #a6613c);
		color: #fff;
	}
	.ik-rev-diff__heading {
		margin: 12px 0 6px;
		font-size: 0.9rem;
	}
	.ik-rev-diff__list {
		list-style: none;
		margin: 0;
		padding: 0;
		display: flex;
		flex-direction: column;
		gap: 8px;
	}
	.ik-rev-diff__row {
		border: 1px solid var(--ik-panel-border, #e2e8f0);
		border-left-width: 4px;
		border-radius: 6px;
		padding: 8px 10px;
	}
	.ik-rev-diff__row--added { border-left-color: #16a34a; }
	.ik-rev-diff__row--removed { border-left-color: #dc2626; }
	.ik-rev-diff__row--moved { border-left-color: #2563eb; }
	.ik-rev-diff__row--changed { border-left-color: #d97706; }
	.ik-rev-diff__row-head {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
		align-items: center;
		font-size: 0.85rem;
	}
	.ik-rev-diff__kind {
		font-weight: 600;
	}
	.ik-rev-diff__words {
		margin-top: 6px;
		font-size: 0.9rem;
		line-height: 1.5;
	}
	.ik-rev-diff__words ins {
		background: #dcfce7;
		color: #166534;
		text-decoration: none;
		padding: 0 2px;
	}
	.ik-rev-diff__words del {
		background: #fee2e2;
		color: #991b1b;
		padding: 0 2px;
	}
	.ik-rev-diff__json {
		margin: 6px 0 0;
		font-size: 0.78rem;
		overflow: auto;
	}
	.ik-rev-diff__warn {
		padding: 8px 10px;
		border-radius: 6px;
		background: #fef3c7;
		color: #92400e;
		font-size: 0.85rem;
	}
	.ik-rev-diff__empty {
		color: var(--ik-panel-text-muted, #64748b);
	}
	.ik-rev-preview-grid {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
		gap: 12px;
	}
	.ik-rev-preview-label {
		font-weight: 600;
		font-size: 0.85rem;
		margin-bottom: 6px;
	}
	.ik-rev-preview-frame {
		width: 100%;
		min-height: 360px;
		border: 1px solid var(--ik-panel-border, #cbd5e1);
		border-radius: 6px;
		background: #fff;
	}
</style>
