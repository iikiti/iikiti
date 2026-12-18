<script>
	import { onMount, onDestroy, tick } from 'svelte';
	import {
		threads,
		counts,
		statusFilter,
		scopeFilter,
		activeBlockAnchor,
		highlightedThreadId,
		composerRequested,
		loading,
		error,
		refreshThreads,
		createThread,
		addReply,
		editComment,
		deleteComment,
		resolveThread,
		reopenThread,
		setPanelVisible,
		jumpToBlock,
		splitMentions,
	} from './EditorialCommentsStore.js';
	import MentionTextarea from './MentionTextarea.svelte';

	let { config = {}, onClose = undefined } = $props();

	const STATUS_TABS = ['open', 'resolved', 'all'];
	const panelId = $props.id();

	let newBody = $state('');
	let composerOpen = $state(false);
	let busy = $state(false);
	let replyDrafts = $state({});
	let editingCommentId = $state(null);
	let editDraft = $state('');
	let confirmDeleteId = $state(null);
	let composerRef = $state(null);
	let editRef = $state(null);

	const currentUserId = $derived(Number(config?.user?.id ?? window?.iikiti?.config?.user?.id ?? 0));
	const isAdmin = $derived(Boolean(config?.isGlobalAdmin ?? window?.iikiti?.config?.isGlobalAdmin ?? false));

	const visibleThreads = $derived.by(() => {
		const list = $threads;
		if ($scopeFilter === 'block' && $activeBlockAnchor?.id) {
			return list.filter((t) => t.blockId === $activeBlockAnchor.id);
		}
		return list;
	});

	$effect(() => {
		if ($composerRequested) {
			composerRequested.set(false);
			composerOpen = true;
			void tick().then(() => composerRef?.focus?.());
		}
	});

	function isBlockPresent(blockId) {
		if (!blockId || typeof document === 'undefined') return false;
		return Boolean(document.querySelector(`[data-block-id="${CSS.escape(blockId)}"]`));
	}

	function setFilter(next) {
		statusFilter.set(next);
		void refreshThreads();
	}

	function handleTabKeydown(event, currentTab) {
		const idx = STATUS_TABS.indexOf(currentTab);
		let nextIdx = -1;
		if (event.key === 'ArrowRight') nextIdx = (idx + 1) % STATUS_TABS.length;
		else if (event.key === 'ArrowLeft') nextIdx = (idx - 1 + STATUS_TABS.length) % STATUS_TABS.length;
		else if (event.key === 'Home') nextIdx = 0;
		else if (event.key === 'End') nextIdx = STATUS_TABS.length - 1;
		if (nextIdx >= 0) {
			event.preventDefault();
			setFilter(STATUS_TABS[nextIdx]);
			const targetBtn = document.getElementById(`${panelId}-tab-${STATUS_TABS[nextIdx]}`);
			targetBtn?.focus();
		}
	}

	async function openComposerForSelected() {
		const selectedId = window?.iikiti?.editor?.document?.getSelected?.() ?? null;
		if (selectedId && !$activeBlockAnchor) {
			activeBlockAnchor.set({ id: selectedId, label: `Block ${selectedId}` });
		}
		composerOpen = true;
		await tick();
		composerRef?.focus?.();
	}

	async function handleCreate() {
		if (busy || !newBody.trim()) return;
		busy = true;
		try {
			const anchor = $activeBlockAnchor;
			const created = await createThread({
				body: newBody,
				blockId: anchor?.id ?? null,
				blockLabelSnapshot: anchor?.label ?? null,
			});
			if (created) {
				newBody = '';
				composerOpen = false;
			}
		} finally {
			busy = false;
		}
	}

	async function handleReply(threadId) {
		const body = String(replyDrafts[threadId] ?? '').trim();
		if (busy || !body) return;
		busy = true;
		try {
			const ok = await addReply(threadId, body);
			if (ok) {
				replyDrafts = { ...replyDrafts, [threadId]: '' };
			}
		} finally {
			busy = false;
		}
	}

	async function startEdit(comment) {
		editingCommentId = comment.id;
		editDraft = comment.body;
		confirmDeleteId = null;
		await tick();
		editRef?.focus?.();
	}

	async function saveEdit(commentId) {
		if (busy || !editDraft.trim()) return;
		busy = true;
		try {
			const ok = await editComment(commentId, editDraft);
			if (ok) {
				editingCommentId = null;
				editDraft = '';
			}
		} finally {
			busy = false;
		}
	}

	async function confirmDelete(commentId) {
		if (busy) return;
		busy = true;
		try {
			const ok = await deleteComment(commentId);
			if (ok) confirmDeleteId = null;
		} finally {
			busy = false;
		}
	}

	async function handleResolve(threadId) {
		if (busy) return;
		busy = true;
		try {
			await resolveThread(threadId);
		} finally {
			busy = false;
		}
	}

	async function handleReopen(threadId) {
		if (busy) return;
		busy = true;
		try {
			await reopenThread(threadId);
		} finally {
			busy = false;
		}
	}

	function handleFocus() {
		void refreshThreads();
	}

	onMount(() => {
		setPanelVisible(true);
		window.addEventListener('focus', handleFocus);
		if (typeof window !== 'undefined') {
			const params = new URLSearchParams(window.location.search);
			const threadParam = params.get('thread');
			if (threadParam && /^\d+$/.test(threadParam)) {
				highlightedThreadId.set(Number(threadParam));
			}
			const blockParam = params.get('block');
			if (blockParam) {
				activeBlockAnchor.set({ id: blockParam, label: `Block ${blockParam}` });
				scopeFilter.set('block');
				jumpToBlock(blockParam);
			}
		}
	});

	onDestroy(() => {
		setPanelVisible(false);
		window.removeEventListener('focus', handleFocus);
	});
</script>

<div class="iikiti-ec-panel">
	<div class="iikiti-ec-toolbar">
		<div class="iikiti-ec-tabs" role="tablist" aria-label="Comment thread status">
			<button
				id={`${panelId}-tab-open`}
				type="button"
				role="tab"
				tabindex={$statusFilter === 'open' ? 0 : -1}
				aria-selected={$statusFilter === 'open'}
				aria-controls={`${panelId}-tabpanel`}
				class:active={$statusFilter === 'open'}
				onclick={() => setFilter('open')}
				onkeydown={(e) => handleTabKeydown(e, 'open')}
			>
				Open ({$counts.openThreads})
			</button>
			<button
				id={`${panelId}-tab-resolved`}
				type="button"
				role="tab"
				tabindex={$statusFilter === 'resolved' ? 0 : -1}
				aria-selected={$statusFilter === 'resolved'}
				aria-controls={`${panelId}-tabpanel`}
				class:active={$statusFilter === 'resolved'}
				onclick={() => setFilter('resolved')}
				onkeydown={(e) => handleTabKeydown(e, 'resolved')}
			>
				Resolved ({$counts.resolvedThreads})
			</button>
			<button
				id={`${panelId}-tab-all`}
				type="button"
				role="tab"
				tabindex={$statusFilter === 'all' ? 0 : -1}
				aria-selected={$statusFilter === 'all'}
				aria-controls={`${panelId}-tabpanel`}
				class:active={$statusFilter === 'all'}
				onclick={() => setFilter('all')}
				onkeydown={(e) => handleTabKeydown(e, 'all')}
			>
				All
			</button>
		</div>
		<div class="iikiti-ec-actions">
			{#if $activeBlockAnchor}
				<button
					type="button"
					class="iikiti-ec-chip"
					aria-pressed={$scopeFilter === 'block'}
					onclick={() => scopeFilter.set($scopeFilter === 'block' ? 'all' : 'block')}
				>
					{$scopeFilter === 'block' ? 'This block' : 'All blocks'}
				</button>
			{/if}
			<button type="button" class="iikiti-ec-btn-primary" onclick={openComposerForSelected}>+ New</button>
		</div>
	</div>

	{#if $error}
		<div class="iikiti-ec-error" role="alert">{$error}</div>
	{/if}

	{#if composerOpen}
		<div class="iikiti-ec-composer">
			<div class="iikiti-ec-composer__header">
				<span>{$activeBlockAnchor ? `Anchored to ${$activeBlockAnchor.label}` : 'Document-level comment'}</span>
				{#if $activeBlockAnchor}
					<button type="button" class="iikiti-ec-link" onclick={() => activeBlockAnchor.set(null)}>Clear anchor</button>
				{/if}
			</div>
			<MentionTextarea
				bind:this={composerRef}
				bind:value={newBody}
				ariaLabel="New review comment"
				disabled={busy}
				onSubmit={handleCreate}
			/>
			<div class="iikiti-ec-composer__footer">
				<span class="iikiti-ec-hint">Ctrl/Cmd+Enter to post</span>
				<div class="iikiti-ec-composer__buttons">
					<button type="button" class="iikiti-ec-btn" disabled={busy} onclick={() => { composerOpen = false; newBody = ''; }}>Cancel</button>
					<button type="button" class="iikiti-ec-btn-primary" disabled={busy || !newBody.trim()} onclick={handleCreate}>Post</button>
				</div>
			</div>
		</div>
	{/if}

	<div id={`${panelId}-tabpanel`} role="tabpanel" aria-labelledby={`${panelId}-tab-${$statusFilter}`}>
		{#if $loading && visibleThreads.length === 0}
			<p class="iikiti-ec-empty" role="status" aria-busy="true">Loading review threads...</p>
		{:else if visibleThreads.length === 0}
			<p class="iikiti-ec-empty">No {$statusFilter === 'all' ? '' : $statusFilter + ' '}review threads yet.</p>
		{:else}
			<div class="iikiti-ec-list">
				{#each visibleThreads as thread (thread.id)}
					{@const missingBlock = thread.blockId && !isBlockPresent(thread.blockId)}
					{@const anchorLabel = thread.blockLabelSnapshot || (thread.blockId ? `Block ${thread.blockId}` : 'Document comment')}
					<article
						class="iikiti-ec-thread"
						class:resolved={thread.status === 'resolved'}
						class:highlighted={$highlightedThreadId === thread.id}
					>
						<header class="iikiti-ec-thread__header">
							{#if thread.blockId && !missingBlock}
								<button
									type="button"
									class="iikiti-ec-anchor"
									aria-label={`Jump to ${anchorLabel}`}
									onclick={() => jumpToBlock(thread.blockId)}
								>
									{anchorLabel}
								</button>
							{:else if thread.blockId && missingBlock}
								<span class="iikiti-ec-anchor-doc">{anchorLabel}</span>
								<span class="iikiti-ec-badge-orphaned">Block removed</span>
							{:else}
								<span class="iikiti-ec-anchor-doc">Document</span>
							{/if}
							{#if thread.status === 'open'}
								<button
									type="button"
									class="iikiti-ec-link"
									disabled={busy}
									aria-label={`Resolve thread on ${anchorLabel}`}
									onclick={() => handleResolve(thread.id)}
								>Resolve</button>
							{:else}
								<button
									type="button"
									class="iikiti-ec-link"
									disabled={busy}
									aria-label={`Reopen thread on ${anchorLabel}`}
									onclick={() => handleReopen(thread.id)}
								>Reopen</button>
							{/if}
						</header>

						<div class="iikiti-ec-comments">
							{#each thread.comments ?? [] as comment (comment.id)}
								<div class="iikiti-ec-comment">
									<div class="iikiti-ec-comment__meta">
										<strong>{comment.authorDisplayName}</strong>
										{#if !comment.isDeleted && (isAdmin || (currentUserId > 0 && comment.authorUserId === currentUserId))}
											<span class="iikiti-ec-comment__controls">
												{#if confirmDeleteId === comment.id}
													<button
														type="button"
														class="iikiti-ec-link iikiti-ec-link--danger"
														disabled={busy}
														onclick={() => confirmDelete(comment.id)}
													>Confirm</button>
													<button
														type="button"
														class="iikiti-ec-link"
														disabled={busy}
														onclick={() => { confirmDeleteId = null; }}
													>Cancel</button>
												{:else}
													<button
														type="button"
														class="iikiti-ec-link"
														disabled={busy}
														aria-label={`Edit comment by ${comment.authorDisplayName}`}
														onclick={() => startEdit(comment)}
													>Edit</button>
													<button
														type="button"
														class="iikiti-ec-link"
														disabled={busy}
														aria-label={`Delete comment by ${comment.authorDisplayName}`}
														onclick={() => { confirmDeleteId = comment.id; }}
													>Delete</button>
												{/if}
											</span>
										{/if}
									</div>
									{#if comment.isDeleted}
										<p class="iikiti-ec-comment__deleted">Comment deleted</p>
									{:else if editingCommentId === comment.id}
										<MentionTextarea
											bind:this={editRef}
											bind:value={editDraft}
											ariaLabel="Edit comment"
											rows={2}
											disabled={busy}
											onSubmit={() => saveEdit(comment.id)}
										/>
										<div class="iikiti-ec-composer__footer">
											<span class="iikiti-ec-hint">Ctrl/Cmd+Enter to save</span>
											<div class="iikiti-ec-composer__buttons">
												<button type="button" class="iikiti-ec-btn" disabled={busy} onclick={() => { editingCommentId = null; }}>Cancel</button>
												<button type="button" class="iikiti-ec-btn-primary" disabled={busy || !editDraft.trim()} onclick={() => saveEdit(comment.id)}>Save</button>
											</div>
										</div>
									{:else}
										<p class="iikiti-ec-comment__body">
											{#each splitMentions(comment.body) as part}
												{#if part.type === 'mention'}
													<span class="iikiti-ec-mention">{part.value}</span>
												{:else}
													{part.value}
												{/if}
											{/each}
										</p>
									{/if}
								</div>
							{/each}
						</div>

						<div class="iikiti-ec-reply">
							<MentionTextarea
								bind:value={() => replyDrafts[thread.id] ?? '', (v) => { replyDrafts = { ...replyDrafts, [thread.id]: v }; }}
								ariaLabel={`Reply to thread on ${anchorLabel}`}
								rows={2}
								placeholder="Reply... (@mention)"
								disabled={busy}
								onSubmit={() => handleReply(thread.id)}
							/>
							<button
								type="button"
								class="iikiti-ec-btn"
								disabled={busy || !String(replyDrafts[thread.id] ?? '').trim()}
								onclick={() => handleReply(thread.id)}
							>Reply</button>
						</div>
					</article>
				{/each}
			</div>
		{/if}
	</div>
</div>

<style>
	.iikiti-ec-panel { display: flex; flex-direction: column; gap: 10px; padding: 10px; font-size: 0.85rem; color: var(--ik-panel-text, inherit); }
	.iikiti-ec-toolbar { display: flex; flex-direction: column; gap: 8px; }
	.iikiti-ec-tabs { display: flex; gap: 4px; }
	.iikiti-ec-tabs button {
		flex: 1; min-height: 28px; padding: 5px 6px; border: 1px solid var(--ik-panel-border, #d1d5db); border-radius: 5px;
		background: transparent; color: inherit; font-size: 0.78rem; cursor: pointer;
	}
	.iikiti-ec-tabs button.active { background: var(--ik-accent, #2563eb); color: #fff; border-color: var(--ik-accent, #2563eb); }
	.iikiti-ec-actions { display: flex; justify-content: space-between; align-items: center; gap: 6px; }
	.iikiti-ec-chip, .iikiti-ec-btn, .iikiti-ec-btn-primary {
		min-height: 28px; padding: 4px 10px; border-radius: 5px; border: 1px solid var(--ik-panel-border, #d1d5db);
		background: transparent; color: inherit; font-size: 0.78rem; cursor: pointer;
	}
	.iikiti-ec-btn-primary { background: var(--ik-accent, #2563eb); color: #fff; border-color: var(--ik-accent, #2563eb); }
	.iikiti-ec-panel button:focus-visible { outline: 2px solid var(--ik-accent, #2563eb); outline-offset: 2px; }
	.iikiti-ec-error {
		padding: 6px 8px; border-radius: 5px; font-size: 0.8rem;
		border: 1px solid color-mix(in srgb, var(--ik-danger, #b91c1c) 35%, transparent);
		background: color-mix(in srgb, var(--ik-danger, #b91c1c) 12%, var(--ik-panel-bg, #fff));
		color: var(--ik-danger, #991b1b);
	}
	.iikiti-ec-empty { margin: 8px 0; color: var(--ik-panel-text-muted, #6b7280); font-size: 0.82rem; }
	.iikiti-ec-composer { display: flex; flex-direction: column; gap: 6px; padding: 8px; border: 1px solid var(--ik-panel-border, #d1d5db); border-radius: 6px; }
	.iikiti-ec-composer__header, .iikiti-ec-composer__footer { display: flex; justify-content: space-between; align-items: center; gap: 6px; font-size: 0.76rem; }
	.iikiti-ec-composer__buttons { display: inline-flex; gap: 6px; }
	.iikiti-ec-hint { color: var(--ik-panel-text-muted, #6b7280); font-size: 0.72rem; }
	.iikiti-ec-list { display: flex; flex-direction: column; gap: 10px; }
	.iikiti-ec-thread { padding: 8px; border: 1px solid var(--ik-panel-border, #d1d5db); border-radius: 6px; display: flex; flex-direction: column; gap: 8px; }
	.iikiti-ec-thread.resolved { background: color-mix(in srgb, var(--ik-panel-border, #d1d5db) 15%, transparent); }
	.iikiti-ec-thread.highlighted { border-color: var(--ik-accent, #2563eb); box-shadow: 0 0 0 2px color-mix(in srgb, var(--ik-accent, #2563eb) 25%, transparent); }
	.iikiti-ec-thread__header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px; }
	.iikiti-ec-anchor { min-height: 24px; padding: 2px 4px; border: 0; background: none; color: var(--ik-accent, #2563eb); font-weight: 600; font-size: 0.78rem; cursor: pointer; text-align: left; }
	.iikiti-ec-anchor-doc { font-weight: 600; font-size: 0.78rem; color: var(--ik-panel-text-muted, #6b7280); }
	.iikiti-ec-badge-orphaned {
		padding: 2px 6px; border-radius: 999px; font-size: 0.7rem;
		background: color-mix(in srgb, #b45309 16%, var(--ik-panel-bg, #fff));
		color: #b45309;
	}
	.iikiti-ec-link { min-height: 24px; padding: 2px 6px; border: 0; background: none; color: var(--ik-accent, #2563eb); font-size: 0.75rem; cursor: pointer; }
	.iikiti-ec-link--danger { color: var(--ik-danger, #b91c1c); }
	.iikiti-ec-comments { display: flex; flex-direction: column; gap: 6px; }
	.iikiti-ec-comment__meta { display: flex; justify-content: space-between; align-items: center; font-size: 0.76rem; }
	.iikiti-ec-comment__controls { display: inline-flex; gap: 4px; }
	.iikiti-ec-comment__body { margin: 2px 0 0; white-space: pre-wrap; word-break: break-word; }
	.iikiti-ec-comment__deleted { margin: 2px 0 0; font-style: italic; color: var(--ik-panel-text-muted, #6b7280); }
	.iikiti-ec-mention { font-weight: 600; color: var(--ik-accent, #2563eb); background: color-mix(in srgb, var(--ik-accent, #2563eb) 10%, transparent); border-radius: 3px; padding: 0 2px; }
	.iikiti-ec-reply { display: flex; flex-direction: column; gap: 4px; align-items: flex-end; }
</style>
