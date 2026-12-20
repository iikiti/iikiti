<script lang="ts">
	import Badge from './Badge.svelte';
	import type { ApiClient } from '../lib/api.js';

	interface BrokenItem {
		targetType: string;
		targetId: string;
		targetKey?: string | null;
		relationType: string;
		fieldPath: string;
		isDraft: boolean;
		brokenReason?: string | null;
	}

	let {
		sourceType,
		sourceId,
		apiClient = null,
	}: {
		sourceType: string;
		sourceId: string | number;
		apiClient?: ApiClient | null;
	} = $props();

	let items = $state<BrokenItem[]>([]);
	let expanded = $state(false);
	let loaded = $state(false);
	let error = $state('');
	let loadSeq = 0;

	const detailsId = $derived(`broken-refs-${sourceType}-${sourceId}`);

	async function loadBroken() {
		const seq = ++loadSeq;
		error = '';
		if (!sourceType || sourceId === '' || sourceId === null || sourceId === undefined) {
			items = [];
			loaded = true;
			return;
		}
		if (!apiClient) {
			items = [];
			error = 'Unable to check broken references (missing API client).';
			loaded = true;
			return;
		}
		try {
			const res = await apiClient.getOutgoingReferences(sourceType, String(sourceId), { brokenOnly: true });
			if (seq !== loadSeq) return;
			items = Array.isArray(res?.items) ? res.items : [];
		} catch (err: any) {
			if (seq !== loadSeq) return;
			items = [];
			error = err?.body?.error || err?.message || 'Could not load broken references.';
		} finally {
			if (seq === loadSeq) {
				loaded = true;
			}
		}
	}

	$effect(() => {
		void sourceType;
		void sourceId;
		void apiClient;
		void loadBroken();
	});

	function formatReason(reason?: string | null): string {
		switch (reason) {
			case 'target_deleted':
				return 'Deleted';
			case 'target_unpublished':
				return 'Unpublished';
			case 'target_archived':
				return 'Archived';
			case 'target_disabled':
				return 'Disabled';
			case 'path_changed':
				return 'Path changed';
			default:
				return 'Not found';
		}
	}
</script>

{#if loaded && error}
	<div role="alert" class="flex items-center justify-between gap-2 rounded-md border border-danger/40 bg-danger-subtle/50 px-3 py-2 text-xs text-danger">
		<span>{error}</span>
		<button type="button" class="underline" onclick={loadBroken}>Retry</button>
	</div>
{:else if loaded && items.length > 0}
	<div role="status" class="rounded-md border border-warning/40 bg-warning-subtle/50 px-3 py-2 text-xs">
		<div class="flex items-center justify-between gap-2">
			<div class="flex items-center gap-2 font-medium">
				<Badge status="warning">{items.length} Broken</Badge>
				<span>
					This item has {items.length} broken outgoing reference{items.length === 1 ? '' : 's'}.
				</span>
			</div>
			<button
				type="button"
				class="text-accent hover:underline"
				aria-expanded={expanded}
				aria-controls={detailsId}
				onclick={() => (expanded = !expanded)}
			>
				{expanded ? 'Hide details' : 'Show details'}
			</button>
		</div>

		{#if expanded}
			<ul id={detailsId} class="mt-2 space-y-1 border-t border-warning/30 pt-2">
				{#each items as item, idx (`${item.targetType}:${item.targetId}:${item.relationType}:${item.fieldPath}:${item.isDraft}:${idx}`)}
					<li class="flex flex-wrap items-center justify-between gap-2">
						<span>
							<span class="font-mono text-[11px]">{item.fieldPath || item.relationType}</span>
							→ <strong>{item.targetType.replace(/_/g, ' ')}</strong>
							<span class="text-text-muted">{item.targetKey || item.targetId}</span>
						</span>
						<Badge status="danger" outline={true}>{formatReason(item.brokenReason)}</Badge>
					</li>
				{/each}
			</ul>
		{/if}
	</div>
{/if}
