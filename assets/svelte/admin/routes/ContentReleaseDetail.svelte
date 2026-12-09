<script lang="ts">
	import ReleaseItemPickerModal from '../components/ReleaseItemPickerModal.svelte';

	interface ReleaseItem {
		id: number;
		adapterKey: string;
		targetType: string;
		targetId: number | null;
		operation: string;
		pinnedRevisionNumber: number | null;
		baselineRevisionNumber: number | null;
		sortOrder: number;
		isActive: boolean;
	}

	interface ReleaseConflict {
		itemId: number;
		code: string;
		message: string;
		blocking: boolean;
	}

	interface ReleaseExecution {
		id: number;
		action: string;
		status: string;
		startedAt: string;
		completedAt: string | null;
		errorMessage: string | null;
	}

	interface PreviewLink {
		tokenId: string;
		label: string;
		entryPath: string;
		url?: string;
		expiresAt: string;
		maxViews: number | null;
		accessCount: number;
	}

	interface ReleaseDetail {
		id: number;
		name: string;
		description: string;
		status: string;
		scheduledAt: string | null;
		publishedAt: string | null;
		rolledBackAt: string | null;
		rollbackAvailable: boolean;
		items: ReleaseItem[];
		conflicts: ReleaseConflict[];
		executions: ReleaseExecution[];
	}

	let release = $state<ReleaseDetail | null>(null);
	let previews = $state<PreviewLink[]>([]);
	let activeTab = $state<'items' | 'previews' | 'executions'>('items');
	let showPicker = $state(false);
	let loading = $state(false);
	let busy = $state(false);
	let error = $state('');
	let notice = $state('');
	let scheduleInput = $state('');
	let previewLabel = $state('');
	let previewEntryPath = $state('/');
	let lastCreatedPreviewUrl = $state('');

	function getReleaseIdFromUrl(): number {
		const params = new URLSearchParams(window.location.search);
		return Number(params.get('id') || 0);
	}

	async function loadAll() {
		const id = getReleaseIdFromUrl();
		if (!id) {
			error = 'Missing release ID.';
			return;
		}
		loading = true;
		error = '';
		try {
			const [relRes, prevRes] = await Promise.all([
				fetch(`/api/content/releases/${id}`, { headers: { Accept: 'application/json' } }),
				fetch(`/api/content/releases/${id}/previews`, { headers: { Accept: 'application/json' } }),
			]);
			if (!relRes.ok) throw new Error(`Failed to load release (${relRes.status})`);
			release = await relRes.json();
			if (prevRes.ok) {
				const p = await prevRes.json();
				previews = Array.isArray(p.items) ? p.items : [];
			}
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load release.';
		} finally {
			loading = false;
		}
	}

	async function runTransition(transition: string, payload: Record<string, unknown> = {}) {
		if (!release || busy) return;
		busy = true;
		error = '';
		notice = '';
		try {
			const res = await fetch(`/api/content/releases/${release.id}/transitions/${transition}`, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
				body: JSON.stringify(payload),
			});
			if (!res.ok) {
				const err = await res.json().catch(() => ({}));
				throw new Error(err.detail || err.message || `Transition "${transition}" failed (${res.status})`);
			}
			release = await res.json();
			notice = `Transition "${transition}" succeeded.`;
		} catch (e) {
			error = e instanceof Error ? e.message : 'Transition failed.';
		} finally {
			busy = false;
		}
	}

	async function handleRollback(force = false) {
		if (!release || busy) return;
		busy = true;
		error = '';
		notice = '';
		try {
			const res = await fetch(`/api/content/releases/${release.id}/rollback`, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
				body: JSON.stringify({ force, reason: force ? 'Force rollback from Admin UI' : 'Grouped rollback from Admin UI' }),
			});
			if (!res.ok) {
				const err = await res.json().catch(() => ({}));
				throw new Error(err.detail || err.message || `Rollback failed (${res.status})`);
			}
			const data = await res.json();
			if (data.release) release = data.release;
			notice = 'Release rolled back atomically.';
		} catch (e) {
			error = e instanceof Error ? e.message : 'Rollback failed.';
		} finally {
			busy = false;
		}
	}

	async function itemAction(itemId: number, action: 'repin' | 'accept_baseline' | 'remove') {
		if (!release || busy) return;
		busy = true;
		error = '';
		try {
			const url = `/api/content/releases/${release.id}/items/${itemId}`;
			const res =
				action === 'remove'
					? await fetch(url, { method: 'DELETE' })
					: await fetch(url, {
							method: 'PATCH',
							headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
							body: JSON.stringify({ action }),
						});
			if (!res.ok) {
				const err = await res.json().catch(() => ({}));
				throw new Error(err.detail || err.message || `Item action failed (${res.status})`);
			}
			await loadAll();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Item action failed.';
		} finally {
			busy = false;
		}
	}

	async function createPreviewLink(event: Event) {
		event.preventDefault();
		if (!release || busy) return;
		busy = true;
		error = '';
		try {
			const res = await fetch(`/api/content/releases/${release.id}/previews`, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
				body: JSON.stringify({
					label: previewLabel.trim(),
					entryPath: previewEntryPath.trim() || '/',
					ttl: 86400,
				}),
			});
			if (!res.ok) {
				const err = await res.json().catch(() => ({}));
				throw new Error(err.detail || err.message || `Preview creation failed (${res.status})`);
			}
			const created = await res.json();
			lastCreatedPreviewUrl = created.url || '';
			previewLabel = '';
			await loadAll();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to create preview link.';
		} finally {
			busy = false;
		}
	}

	async function revokePreview(tokenId: string) {
		if (busy) return;
		busy = true;
		try {
			await fetch(`/api/content/releases/previews/${tokenId}`, { method: 'DELETE' });
			await loadAll();
		} finally {
			busy = false;
		}
	}

	$effect(() => {
		loadAll();
	});
</script>

<div class="p-6 max-w-6xl mx-auto space-y-6">
	<a href="/admin/content/releases" class="text-xs text-blue-600 hover:underline">&larr; Back to Releases</a>

	{#if error}
		<div class="p-3 rounded bg-red-50 dark:bg-red-900/30 text-red-700 dark:text-red-300 text-sm">{error}</div>
	{/if}
	{#if notice}
		<div class="p-3 rounded bg-green-50 dark:bg-green-900/30 text-green-700 dark:text-green-300 text-sm">{notice}</div>
	{/if}

	{#if loading && !release}
		<p class="text-sm opacity-70">Loading release…</p>
	{:else if release}
		<div class="flex flex-wrap items-start justify-between gap-4 border-b pb-4">
			<div>
				<div class="flex items-center gap-2">
					<h1 class="text-2xl font-semibold">{release.name}</h1>
					<span class="px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-200 dark:bg-gray-700">
						{release.status}
					</span>
				</div>
				{#if release.description}
					<p class="text-sm opacity-75 mt-1">{release.description}</p>
				{/if}
			</div>

			<div class="flex flex-wrap items-center gap-2">
				{#if release.status === 'draft'}
					<button type="button" class="px-3 py-1.5 rounded border text-sm" onclick={() => (showPicker = true)}>
						+ Add Item
					</button>
					<button
						type="button"
						disabled={busy}
						class="px-3 py-1.5 rounded bg-blue-600 text-white text-sm font-medium"
						onclick={() => runTransition('submit_for_review')}
					>
						Submit for Review
					</button>
				{:else if release.status === 'in_review'}
					<button type="button" disabled={busy} class="px-3 py-1.5 rounded border text-sm" onclick={() => runTransition('request_changes')}>
						Request Changes
					</button>
					<button type="button" disabled={busy} class="px-3 py-1.5 rounded bg-green-600 text-white text-sm font-medium" onclick={() => runTransition('approve')}>
						Approve Release
					</button>
				{:else if release.status === 'approved' || release.status === 'scheduled'}
					<input
						type="datetime-local"
						bind:value={scheduleInput}
						class="px-2 py-1 border rounded text-xs bg-transparent"
					/>
					<button
						type="button"
						disabled={busy || !scheduleInput}
						class="px-3 py-1.5 rounded border text-sm"
						onclick={() => runTransition('schedule', { scheduledAt: new Date(scheduleInput).toISOString() })}
					>
						Schedule
					</button>
					<button type="button" disabled={busy} class="px-3 py-1.5 rounded bg-green-600 text-white text-sm font-medium" onclick={() => runTransition('publish_now')}>
						Publish Now
					</button>
				{:else if release.status === 'published' && release.rollbackAvailable}
					<button type="button" disabled={busy} class="px-3 py-1.5 rounded bg-red-600 text-white text-sm font-medium" onclick={() => handleRollback(false)}>
						Rollback Release
					</button>
				{/if}
			</div>
		</div>

		<div class="flex gap-2 border-b pb-2">
			<button type="button" class="px-3 py-1.5 rounded text-sm {activeTab === 'items' ? 'bg-blue-600 text-white' : 'bg-gray-100 dark:bg-gray-800'}" onclick={() => (activeTab = 'items')}>
				Items ({release.items.length})
			</button>
			<button type="button" class="px-3 py-1.5 rounded text-sm {activeTab === 'previews' ? 'bg-blue-600 text-white' : 'bg-gray-100 dark:bg-gray-800'}" onclick={() => (activeTab = 'previews')}>
				Shareable Previews ({previews.length})
			</button>
			<button type="button" class="px-3 py-1.5 rounded text-sm {activeTab === 'executions' ? 'bg-blue-600 text-white' : 'bg-gray-100 dark:bg-gray-800'}" onclick={() => (activeTab = 'executions')}>
				Executions ({release.executions.length})
			</button>
		</div>

		{#if activeTab === 'items'}
			{#if release.items.length === 0}
				<p class="text-sm opacity-70">No items staged yet.</p>
			{:else}
				<div class="border rounded-lg divide-y">
					{#each release.items as item}
						{@const itemConflict = release.conflicts.find((c) => c.itemId === item.id)}
						<div class="p-3 flex flex-wrap items-center justify-between gap-2 text-sm">
							<div>
								<span class="font-medium">{item.targetType}</span>
								{#if item.targetId}#{item.targetId}{/if}
								<span class="ml-2 px-2 py-0.5 rounded bg-gray-100 dark:bg-gray-800 text-xs">{item.operation}</span>
								{#if item.pinnedRevisionNumber}
									<span class="ml-2 text-xs opacity-70">rev #{item.pinnedRevisionNumber}</span>
								{/if}
								{#if itemConflict}
									<div class="text-xs text-amber-700 dark:text-amber-400 mt-1">
										⚠ {itemConflict.message}
									</div>
								{/if}
							</div>
							{#if release.status === 'draft'}
								<div class="flex gap-1.5">
									<button type="button" class="px-2 py-1 rounded border text-xs" onclick={() => itemAction(item.id, 'repin')}>Re-pin</button>
									<button type="button" class="px-2 py-1 rounded border text-xs" onclick={() => itemAction(item.id, 'accept_baseline')}>Accept Baseline</button>
									<button type="button" class="px-2 py-1 rounded border text-xs text-red-600" onclick={() => itemAction(item.id, 'remove')}>Remove</button>
								</div>
							{/if}
						</div>
					{/each}
				</div>
			{/if}
		{:else if activeTab === 'previews'}
			<form class="flex flex-wrap gap-2 items-end" onsubmit={createPreviewLink}>
				<div>
					<label class="block text-xs mb-1" for="prev-label">Label</label>
					<input id="prev-label" type="text" bind:value={previewLabel} placeholder="Stakeholder review" class="px-3 py-1.5 border rounded text-sm bg-transparent" />
				</div>
				<div>
					<label class="block text-xs mb-1" for="prev-path">Entry Path</label>
					<input id="prev-path" type="text" bind:value={previewEntryPath} placeholder="/" class="px-3 py-1.5 border rounded text-sm bg-transparent" />
				</div>
				<button type="submit" disabled={busy} class="px-3 py-1.5 rounded bg-blue-600 text-white text-sm font-medium">
					Create Preview Link
				</button>
			</form>

			{#if lastCreatedPreviewUrl}
				<div class="p-3 rounded bg-blue-50 dark:bg-blue-900/30 text-xs space-y-1">
					<div class="font-medium">Shareable Site-Wide Preview URL (copy now):</div>
					<code class="block break-all">{window.location.origin}{lastCreatedPreviewUrl}</code>
				</div>
			{/if}

			<div class="border rounded-lg divide-y">
				{#each previews as link}
					<div class="p-3 flex items-center justify-between text-sm">
						<div>
							<div class="font-medium">{link.label || 'Untitled link'}</div>
							<div class="text-xs opacity-70">
								Path: {link.entryPath} · Views: {link.accessCount}{link.maxViews ? `/${link.maxViews}` : ''} · Expires: {new Date(link.expiresAt).toLocaleString()}
							</div>
						</div>
						<button type="button" class="px-2.5 py-1 rounded border text-xs text-red-600" onclick={() => revokePreview(link.tokenId)}>
							Revoke
						</button>
					</div>
				{/each}
			</div>
		{:else}
			<div class="border rounded-lg divide-y">
				{#each release.executions as exec}
					<div class="p-3 text-sm">
						<div class="flex items-center justify-between">
							<span class="font-medium">{exec.action} — {exec.status}</span>
							<span class="text-xs opacity-70">{new Date(exec.startedAt).toLocaleString()}</span>
						</div>
						{#if exec.errorMessage}
							<div class="text-xs text-red-600 mt-1">{exec.errorMessage}</div>
						{/if}
					</div>
				{/each}
			</div>
		{/if}
	{/if}
</div>

{#if showPicker && release}
	<ReleaseItemPickerModal
		releaseId={release.id}
		onClose={() => (showPicker = false)}
		onAdded={() => loadAll()}
	/>
{/if}
