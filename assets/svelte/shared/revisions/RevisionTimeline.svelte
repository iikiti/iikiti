<script lang="ts">
	import { formatAuthor, formatKindMeta } from './diffHelpers.js';

	interface RevisionItem {
		revisionNumber: number;
		kind: string;
		state: string;
		authorLabel?: string | null;
		changeNote?: string | null;
		createdDate: string;
	}

	interface Props {
		items: RevisionItem[];
		loading?: boolean;
		nextCursor?: number | null;
		selectedNumber?: number | null;
		compareNumber?: number | null;
		onSelect: (num: number) => void;
		onSelectCompare?: (num: number) => void;
		onLoadMore?: () => void;
	}

	let {
		items,
		loading = false,
		nextCursor = null,
		selectedNumber = null,
		compareNumber = null,
		onSelect,
		onSelectCompare,
		onLoadMore,
	}: Props = $props();
</script>

<div class="ik-rev-timeline" role="list" aria-label="Revision history">
	{#if items.length === 0 && !loading}
		<p class="ik-rev-empty">No revisions recorded yet.</p>
	{/if}

	{#each items as item (item.revisionNumber)}
		{@const meta = formatKindMeta(item.kind)}
		<div
			class="ik-rev-item"
			class:is-selected={selectedNumber === item.revisionNumber}
			class:is-compare={compareNumber === item.revisionNumber}
			role="listitem"
		>
			<div class="ik-rev-item__header">
				<button
					type="button"
					class="ik-rev-item__select"
					onclick={() => onSelect(item.revisionNumber)}
					aria-pressed={selectedNumber === item.revisionNumber}
				>
					<span class="ik-rev-num">#{item.revisionNumber}</span>
					<span class="ik-rev-badge ik-rev-badge--{meta.tone}">{meta.label}</span>
					<span class="ik-rev-state">({item.state})</span>
				</button>
				{#if onSelectCompare}
					<button
						type="button"
						class="ik-rev-compare-btn"
						onclick={() => onSelectCompare(item.revisionNumber)}
						aria-pressed={compareNumber === item.revisionNumber}
						title="Use as comparison baseline"
					>
						{compareNumber === item.revisionNumber ? 'Baseline' : 'Compare'}
					</button>
				{/if}
			</div>
			<div class="ik-rev-item__meta">
				<span>{formatAuthor(item.authorLabel)}</span>
				<span>·</span>
				<time datetime={item.createdDate}>{new Date(item.createdDate).toLocaleString()}</time>
			</div>
			{#if item.changeNote}
				<p class="ik-rev-item__note">{item.changeNote}</p>
			{/if}
		</div>
	{/each}

	{#if nextCursor && onLoadMore}
		<button type="button" class="ik-rev-load-more" disabled={loading} onclick={onLoadMore}>
			{loading ? 'Loading…' : 'Load older revisions'}
		</button>
	{/if}
</div>

<style>
	.ik-rev-timeline {
		display: flex;
		flex-direction: column;
		gap: 8px;
	}
	.ik-rev-empty {
		color: var(--ik-panel-text-muted, #64748b);
		font-size: 0.9rem;
		margin: 8px 0;
	}
	.ik-rev-item {
		border: 1px solid var(--ik-panel-border, #e2e8f0);
		border-radius: 8px;
		padding: 10px 12px;
		background: var(--ik-panel-bg, #ffffff);
	}
	.ik-rev-item.is-selected {
		border-color: var(--ik-accent, #a6613c);
		box-shadow: 0 0 0 1px var(--ik-accent, #a6613c);
	}
	.ik-rev-item.is-compare {
		border-style: dashed;
	}
	.ik-rev-item__header {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 8px;
	}
	.ik-rev-item__select {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		background: none;
		border: 0;
		padding: 0;
		cursor: pointer;
		color: inherit;
		font: inherit;
		text-align: left;
	}
	.ik-rev-num {
		font-weight: 700;
	}
	.ik-rev-badge {
		font-size: 0.75rem;
		padding: 2px 7px;
		border-radius: 999px;
		background: #e2e8f0;
		color: #1e293b;
	}
	.ik-rev-badge--success {
		background: #dcfce7;
		color: #166534;
	}
	.ik-rev-badge--warning {
		background: #fef3c7;
		color: #92400e;
	}
	.ik-rev-badge--info {
		background: #dbeafe;
		color: #1e40af;
	}
	.ik-rev-state {
		font-size: 0.78rem;
		color: var(--ik-panel-text-muted, #64748b);
	}
	.ik-rev-compare-btn {
		font-size: 0.75rem;
		padding: 3px 8px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #cbd5e1);
		background: transparent;
		color: inherit;
		cursor: pointer;
	}
	.ik-rev-item__meta {
		display: flex;
		gap: 6px;
		font-size: 0.8rem;
		color: var(--ik-panel-text-muted, #64748b);
		margin-top: 4px;
	}
	.ik-rev-item__note {
		margin: 6px 0 0;
		font-size: 0.85rem;
	}
	.ik-rev-load-more {
		margin-top: 4px;
		padding: 8px 12px;
		border-radius: 6px;
		border: 1px solid var(--ik-panel-border, #cbd5e1);
		background: transparent;
		cursor: pointer;
		color: inherit;
	}
</style>
