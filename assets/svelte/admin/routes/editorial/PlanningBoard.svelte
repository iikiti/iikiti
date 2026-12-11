<script lang="ts">
	import { formatLocalDateTime } from '$lib/publishingDate';
	import {
		BOARD_COLUMNS,
		type BoardColumnKey,
		type EditorialScheduledItem,
		classifyBoardColumn,
	} from './calendarMath';

	interface Props {
		items: EditorialScheduledItem[];
		busy: boolean;
		onColumnDrop: (item: EditorialScheduledItem, fromCol: BoardColumnKey, toCol: BoardColumnKey) => void;
		onOpenReschedule: (item: EditorialScheduledItem) => void;
		onRetry: (item: EditorialScheduledItem) => void;
		onCancelSchedule: (item: EditorialScheduledItem) => void;
	}

	let {
		items,
		busy,
		onColumnDrop,
		onOpenReschedule,
		onRetry,
		onCancelSchedule,
	}: Props = $props();

	let dragged = $state<{ item: EditorialScheduledItem; fromCol: BoardColumnKey } | null>(null);
	let hoverCol = $state<BoardColumnKey | null>(null);

	const grouped = $derived.by(() => {
		const map = new Map<BoardColumnKey, EditorialScheduledItem[]>();
		for (const col of BOARD_COLUMNS) {
			map.set(col.key, []);
		}
		for (const item of items) {
			const col = classifyBoardColumn(item);
			if (col) {
				map.get(col)?.push(item);
			}
		}
		return map;
	});

	const isSafeEditorUrl = (url: string | null): url is string =>
		typeof url === 'string' && /^\/(?![/\\])/.test(url);

	function handleDragStart(item: EditorialScheduledItem, fromCol: BoardColumnKey, e: DragEvent): void {
		if (busy) return;
		dragged = { item, fromCol };
		e.dataTransfer?.setData('text/plain', `${item.objectType}:${item.objectId}`);
		if (e.dataTransfer) {
			e.dataTransfer.effectAllowed = 'move';
		}
	}

	function handleDragOver(col: BoardColumnKey, e: DragEvent): void {
		if (!dragged || busy) return;
		e.preventDefault();
		hoverCol = col;
	}

	function handleDrop(toCol: BoardColumnKey, e: DragEvent): void {
		e.preventDefault();
		const current = dragged;
		dragged = null;
		hoverCol = null;
		if (!current || busy || current.fromCol === toCol) return;
		onColumnDrop(current.item, current.fromCol, toCol);
	}
</script>

<div class="board-grid">
	{#each BOARD_COLUMNS as col (col.key)}
		{@const colItems = grouped.get(col.key) ?? []}
		<div
			class="board-column"
			class:drop-target={hoverCol === col.key}
			role="region"
			aria-label={col.label}
			ondragover={(e) => handleDragOver(col.key, e)}
			ondragleave={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node) && hoverCol === col.key) hoverCol = null; }}
			ondrop={(e) => handleDrop(col.key, e)}
		>
			<div class="board-col-header">
				<span>{col.label}</span>
				<span class="col-count">{colItems.length}</span>
			</div>
			<div class="board-cards" role="list">
				{#each colItems as item (`${item.objectType}:${item.objectId}`)}
					<div
						class="board-card"
						class:halted={item.isHalted}
						draggable={!busy}
						role="listitem"
						ondragstart={(e) => handleDragStart(item, col.key, e)}
						ondragend={() => { dragged = null; hoverCol = null; }}
					>
						<div class="card-title">
							{#if isSafeEditorUrl(item.editorUrl)}
								<a href={item.editorUrl}>{item.title || `${item.objectType}#${item.objectId}`}</a>
							{:else}
								<span>{item.title || `${item.objectType}#${item.objectId}`}</span>
							{/if}
						</div>
						<div class="card-meta">
							<span>{item.contentTypeSlug || item.objectType} #{item.objectId}</span>
							{#if item.locale}<span>{item.locale}</span>{/if}
							{#if (item.releaseIds?.length ?? 0) > 0}<span>{item.releaseIds?.length} release(s)</span>{/if}
						</div>
						{#if item.publishAt}
							<div class="card-time">Publish: {formatLocalDateTime(item.publishAt)}</div>
						{/if}
						{#if item.unpublishAt}
							<div class="card-time">Unpublish: {formatLocalDateTime(item.unpublishAt)}</div>
						{/if}
						{#if item.scheduleLastError}
							<div class="card-error">{item.scheduleLastError}</div>
						{/if}
						<div class="card-actions">
							{#if col.key === 'in_review'}
								<button type="button" onclick={() => onColumnDrop(item, 'in_review', 'approved')} disabled={busy}>Approve</button>
							{:else if col.key === 'approved'}
								<button type="button" onclick={() => onColumnDrop(item, 'approved', 'in_review')} disabled={busy}>Request changes</button>
							{/if}
							<button type="button" onclick={() => onOpenReschedule(item)} disabled={busy}>Reschedule…</button>
							{#if item.isHalted}
								<button type="button" onclick={() => onRetry(item)} disabled={busy}>Retry</button>
							{/if}
							{#if item.publishAt || item.unpublishAt}
								<button type="button" onclick={() => onCancelSchedule(item)} disabled={busy}>Cancel</button>
							{/if}
						</div>
					</div>
				{/each}
				{#if colItems.length === 0}
					<div class="col-empty">No items</div>
				{/if}
			</div>
		</div>
	{/each}
</div>

<style>
	.board-grid {
		display: grid;
		grid-template-columns: repeat(5, minmax(14rem, 1fr));
		gap: 0.75rem;
		overflow-x: auto;
		padding-bottom: 0.5rem;
	}
	.board-column {
		background: #f8fafc;
		border: 1px solid #e2e8f0;
		border-radius: 0.5rem;
		padding: 0.625rem;
		min-height: 20rem;
		display: flex;
		flex-direction: column;
		gap: 0.5rem;
	}
	.board-column.drop-target {
		outline: 2px dashed #2563eb;
		background: #eff6ff;
	}
	.board-col-header {
		display: flex;
		justify-content: space-between;
		align-items: center;
		font-weight: 600;
		font-size: 0.85rem;
		color: #1e293b;
		padding-bottom: 0.35rem;
		border-bottom: 1px solid #e2e8f0;
	}
	.col-count {
		background: #e2e8f0;
		color: #334155;
		border-radius: 999px;
		padding: 0.1rem 0.45rem;
		font-size: 0.75rem;
	}
	.board-cards {
		display: flex;
		flex-direction: column;
		gap: 0.5rem;
	}
	.board-card {
		background: #fff;
		border: 1px solid #cbd5e1;
		border-radius: 0.375rem;
		padding: 0.55rem;
		font-size: 0.8rem;
		display: flex;
		flex-direction: column;
		gap: 0.3rem;
		cursor: grab;
	}
	.board-card.halted {
		border-color: #f87171;
		background: #fef2f2;
	}
	.card-title a,
	.card-title span {
		font-weight: 600;
		color: #0f172a;
		text-decoration: none;
	}
	.card-title a:hover {
		text-decoration: underline;
	}
	.card-meta {
		display: flex;
		flex-wrap: wrap;
		gap: 0.35rem;
		color: #64748b;
		font-size: 0.72rem;
	}
	.card-time {
		font-size: 0.72rem;
		color: #334155;
	}
	.card-error {
		font-size: 0.72rem;
		color: #b91c1c;
	}
	.card-actions {
		display: flex;
		gap: 0.35rem;
		flex-wrap: wrap;
		margin-top: 0.25rem;
	}
	.card-actions button {
		padding: 0.15rem 0.45rem;
		font-size: 0.72rem;
		border: 1px solid #cbd5e1;
		border-radius: 0.25rem;
		background: #fff;
		cursor: pointer;
	}
	.col-empty {
		color: #94a3b8;
		font-size: 0.8rem;
		text-align: center;
		padding: 1rem 0;
	}
</style>
