<script lang="ts">
	import { onMount } from 'svelte';
	import { PageHeader, Button, Badge, Card, Pagination, LoadingState, EmptyState } from '@iikiti/ui';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	interface AdminComment {
		id: number;
		targetId: number;
		targetType: string;
		status: string;
		authorName: string | null;
		authorEmail: string | null;
		bodyText: string | null;
		spamScore: number;
		createdAt: string | null;
	}

	let status = $state('pending');
	let search = $state('');
	let page = $state(1);
	let total = $state(0);
	let items = $state<AdminComment[]>([]);
	let selectedIds = $state<number[]>([]);
	let loading = $state(true);
	let error = $state<string | null>(null);

	async function loadQueue() {
		loading = true;
		error = null;
		try {
			const qs = new URLSearchParams({ status, page: String(page), perPage: '25' });
			if (search.trim()) qs.set('search', search.trim());
			const data = await api.get<{ items: AdminComment[]; total: number }>(
				`/api/admin/plugins/iikiti-comments/comments?${qs.toString()}`,
			);
			items = data.items || [];
			total = data.total || 0;
			selectedIds = [];
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load comments.';
		} finally {
			loading = false;
		}
	}

	function toggleSelect(id: number) {
		selectedIds = selectedIds.includes(id)
			? selectedIds.filter((x) => x !== id)
			: [...selectedIds, id];
	}

	async function transition(id: number, action: string) {
		try {
			await api.post(`/api/admin/plugins/iikiti-comments/comments/${id}/transition`, { transition: action });
			await loadQueue();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Moderation action failed.';
		}
	}

	async function runBulk(action: string) {
		if (selectedIds.length === 0) return;
		try {
			await api.post('/api/admin/plugins/iikiti-comments/comments/bulk', { ids: selectedIds, action });
			await loadQueue();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Bulk action failed.';
		}
	}

	async function deleteComment(id: number) {
		try {
			await api.delete(`/api/admin/plugins/iikiti-comments/comments/${id}`);
			await loadQueue();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Delete failed.';
		}
	}

	onMount(() => {
		void loadQueue();
	});
</script>

<PageHeader title="Comment Moderation" description="Review, approve, reject, or mark comments as spam." />

<div class="flex flex-wrap items-center gap-2 mb-4">
	{#each ['pending', 'approved', 'rejected', 'spam', 'all'] as tab}
		<Button
			variant={status === tab ? 'primary' : 'secondary'}
			onclick={() => { status = tab; page = 1; void loadQueue(); }}
		>
			{tab}
		</Button>
	{/each}
	<input
		type="search"
		class="px-3 py-1.5 border rounded"
		placeholder="Search author or text…"
		bind:value={search}
		onkeydown={(e) => { if (e.key === 'Enter') { page = 1; void loadQueue(); } }}
	/>
	{#if selectedIds.length > 0}
		<div class="flex items-center gap-1.5 ml-auto">
			<span class="text-sm">{selectedIds.length} selected:</span>
			<Button size="sm" onclick={() => runBulk('approve')}>Approve</Button>
			<Button size="sm" variant="secondary" onclick={() => runBulk('reject')}>Reject</Button>
			<Button size="sm" variant="secondary" onclick={() => runBulk('mark_spam')}>Spam</Button>
			<Button size="sm" variant="danger" onclick={() => runBulk('delete')}>Delete</Button>
		</div>
	{/if}
</div>

{#if loading}
	<LoadingState message="Loading comments…" />
{:else if error}
	<Card><p class="text-red-600">{error}</p></Card>
{:else if items.length === 0}
	<EmptyState title="No comments" description="No comments match the current filter." />
{:else}
	<div class="space-y-3">
		{#each items as comment (comment.id)}
			<Card>
				<div class="flex justify-between items-start gap-4">
					<div class="flex items-start gap-3">
						<input
							type="checkbox"
							checked={selectedIds.includes(comment.id)}
							onchange={() => toggleSelect(comment.id)}
						/>
						<div class="space-y-1">
							<div class="flex items-center gap-2">
								<strong>{comment.authorName || 'Anonymous'}</strong>
								{#if comment.authorEmail}
									<span class="text-sm opacity-75">({comment.authorEmail})</span>
								{/if}
								<Badge>{comment.status}</Badge>
								{#if comment.spamScore > 0}
									<Badge>Spam: {comment.spamScore}</Badge>
								{/if}
							</div>
							<p class="text-xs opacity-70">{comment.targetType} #{comment.targetId}</p>
							<p class="mt-2 whitespace-pre-wrap">{comment.bodyText}</p>
						</div>
					</div>
					<div class="flex flex-wrap gap-1.5 shrink-0">
						{#if comment.status !== 'approved'}
							<Button size="sm" onclick={() => transition(comment.id, 'approve')}>Approve</Button>
						{/if}
						{#if comment.status !== 'rejected'}
							<Button size="sm" variant="secondary" onclick={() => transition(comment.id, 'reject')}>Reject</Button>
						{/if}
						{#if comment.status !== 'spam'}
							<Button size="sm" variant="secondary" onclick={() => transition(comment.id, 'mark_spam')}>Spam</Button>
						{/if}
						<Button size="sm" variant="danger" onclick={() => deleteComment(comment.id)}>Delete</Button>
					</div>
				</div>
			</Card>
		{/each}
	</div>
	{#if total > 25}
		<div class="mt-4">
			<Pagination
				currentPage={page}
				totalItems={total}
				itemsPerPage={25}
				onPageChange={(next: number) => { page = next; void loadQueue(); }}
			/>
		</div>
	{/if}
{/if}
