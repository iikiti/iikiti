<script lang="ts">
	import { onMount } from 'svelte';

	type ApiClientLike = {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: any) => Promise<any>;
		patch: (path: string, body?: any) => Promise<any>;
		delete: (path: string) => Promise<any>;
	};

	let { api }: { api: ApiClientLike } = $props();

	const TABS = ['portals', 'share-links', 'requests'] as const;
	type TabId = (typeof TABS)[number];

	let activeTab = $state<TabId>('portals');
	let portals = $state<Array<Record<string, any>>>([]);
	let shareLinks = $state<Array<Record<string, any>>>([]);
	let requests = $state<Array<Record<string, any>>>([]);
	let busy = $state(false);
	let loaded = $state(false);
	let message = $state('');
	let error = $state('');
	let confirmRevokeId = $state<number | null>(null);
	let confirmRejectId = $state<number | null>(null);

	let newPortalSlug = $state('');
	let newPortalTitle = $state('');
	let newShareCollectionId = $state('');
	let newShareLabel = $state('');
	let newShareDays = $state(14);
	let lastRawShareUrl = $state('');
	let copied = $state(false);

	async function loadAll() {
		busy = true;
		error = '';
		try {
			const [p, s, r] = await Promise.all([
				api.get('/api/admin/brand-portal/portals'),
				api.get('/api/admin/brand-portal/share-links'),
				api.get('/api/admin/brand-portal/download-requests'),
			]);
			portals = p?.items ?? [];
			shareLinks = s?.items ?? [];
			requests = r?.items ?? [];
		} catch (e: any) {
			error = e?.message || 'Failed to load Brand Portal data.';
		} finally {
			busy = false;
			loaded = true;
		}
	}

	async function createPortal(e: SubmitEvent) {
		e.preventDefault();
		if (!newPortalSlug.trim() || !newPortalTitle.trim()) return;
		busy = true;
		error = '';
		message = '';
		try {
			await api.post('/api/admin/brand-portal/portals', {
				slug: newPortalSlug.trim(),
				title: newPortalTitle.trim(),
			});
			newPortalSlug = '';
			newPortalTitle = '';
			message = 'Brand Portal created.';
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to create Brand Portal.';
		} finally {
			busy = false;
		}
	}

	async function createShareLink(e: SubmitEvent) {
		e.preventDefault();
		if (!newShareCollectionId.trim() || !newShareLabel.trim()) return;
		busy = true;
		error = '';
		message = '';
		try {
			const res = await api.post('/api/admin/brand-portal/share-links', {
				collectionId: Number(newShareCollectionId),
				label: newShareLabel.trim(),
				expiresInDays: Number(newShareDays) || 14,
			});
			if (res?.shareUrl) {
				lastRawShareUrl = res.shareUrl;
				copied = false;
			}
			newShareCollectionId = '';
			newShareLabel = '';
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to create share link.';
		} finally {
			busy = false;
		}
	}

	async function copyShareUrl() {
		if (!lastRawShareUrl) return;
		try {
			await navigator.clipboard.writeText(window.location.origin + lastRawShareUrl);
			copied = true;
		} catch {
			copied = false;
		}
	}

	async function revokeShareLink(id: number) {
		busy = true;
		error = '';
		try {
			await api.post(`/api/admin/brand-portal/share-links/${id}/revoke`, {});
			confirmRevokeId = null;
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to revoke share link.';
		} finally {
			busy = false;
		}
	}

	async function decideRequest(id: number, action: 'approve' | 'reject') {
		busy = true;
		error = '';
		try {
			await api.post(`/api/admin/brand-portal/download-requests/${id}/${action}`, {});
			confirmRejectId = null;
			await loadAll();
		} catch (err: any) {
			error = err?.message || `Failed to ${action} download request.`;
		} finally {
			busy = false;
		}
	}

	function handleTabKeydown(e: KeyboardEvent, idx: number) {
		if (e.key === 'ArrowRight') {
			activeTab = TABS[(idx + 1) % TABS.length];
		} else if (e.key === 'ArrowLeft') {
			activeTab = TABS[(idx - 1 + TABS.length) % TABS.length];
		} else if (e.key === 'Home') {
			activeTab = TABS[0];
		} else if (e.key === 'End') {
			activeTab = TABS[TABS.length - 1];
		}
	}

	onMount(() => { void loadAll(); });
</script>

<div class="p-6 space-y-6" aria-busy={busy}>
	<div>
		<h1 class="text-2xl font-semibold">Brand portal</h1>
		<p class="text-sm opacity-75">Self-service Brand Kits synced with Design Tokens, expiring DAM share/review links, and partner download approvals.</p>
	</div>

	{#if error}
		<div role="alert" class="text-sm px-3 py-2 rounded border border-danger text-danger">{error}</div>
	{/if}
	{#if message}
		<p role="status" aria-live="polite" class="text-sm px-3 py-2 rounded border">{message}</p>
	{/if}
	{#if lastRawShareUrl}
		<div role="status" aria-live="polite" class="text-sm px-3 py-2 rounded border flex flex-wrap items-center justify-between gap-2">
			<div class="break-all">
				<strong>Copy share URL now (shown once):</strong>
				<code class="ml-2">{lastRawShareUrl}</code>
			</div>
			<div class="space-x-2">
				<button type="button" class="admin-btn" onclick={copyShareUrl}>{copied ? 'Copied' : 'Copy'}</button>
				<button type="button" class="text-xs underline" onclick={() => lastRawShareUrl = ''}>Dismiss</button>
			</div>
		</div>
	{/if}

	<div class="flex flex-wrap gap-2 border-b pb-2" role="tablist" aria-label="Brand portal sections">
		<button id="bp-tab-portals" role="tab" type="button" aria-selected={activeTab === 'portals'} aria-controls="bp-panel-portals" tabindex={activeTab === 'portals' ? 0 : -1} class="admin-tab {activeTab === 'portals' ? 'active' : ''}" onclick={() => activeTab = 'portals'} onkeydown={(e) => handleTabKeydown(e, 0)}>Brand Kits ({portals.length})</button>
		<button id="bp-tab-share-links" role="tab" type="button" aria-selected={activeTab === 'share-links'} aria-controls="bp-panel-share-links" tabindex={activeTab === 'share-links' ? 0 : -1} class="admin-tab {activeTab === 'share-links' ? 'active' : ''}" onclick={() => activeTab = 'share-links'} onkeydown={(e) => handleTabKeydown(e, 1)}>Share Links ({shareLinks.length})</button>
		<button id="bp-tab-requests" role="tab" type="button" aria-selected={activeTab === 'requests'} aria-controls="bp-panel-requests" tabindex={activeTab === 'requests' ? 0 : -1} class="admin-tab {activeTab === 'requests' ? 'active' : ''}" onclick={() => activeTab = 'requests'} onkeydown={(e) => handleTabKeydown(e, 2)}>Download Requests ({requests.length})</button>
	</div>

	{#if activeTab === 'portals'}
		<div id="bp-panel-portals" role="tabpanel" aria-labelledby="bp-tab-portals" class="space-y-4">
			<form class="flex flex-wrap items-end gap-2" onsubmit={createPortal}>
				<div>
					<label for="bp-slug" class="block text-xs mb-1">Slug</label>
					<input id="bp-slug" type="text" class="admin-input" placeholder="e.g. press-kit" required bind:value={newPortalSlug} />
				</div>
				<div class="flex-1 min-w-48">
					<label for="bp-title" class="block text-xs mb-1">Portal title</label>
					<input id="bp-title" type="text" class="admin-input w-full" placeholder="Press Kit" required bind:value={newPortalTitle} />
				</div>
				<button type="submit" class="admin-btn admin-btn-primary" disabled={busy}>Create portal</button>
			</form>
			{#if !loaded && busy}
				<p class="text-sm opacity-75" role="status">Loading brand portals…</p>
			{:else if portals.length === 0}
				<p class="text-sm opacity-75">No Brand Kits created yet.</p>
			{:else}
				<ul class="divide-y text-sm">
					{#each portals as portal (portal.id)}
						<li class="py-2 flex flex-wrap items-center justify-between gap-2">
							<div><strong>{portal.title}</strong> <span class="font-mono text-xs opacity-75">/brand-portal/{portal.slug}</span></div>
							<span class="text-xs opacity-75">{portal.accessMode} · {portal.enabled ? 'enabled' : 'disabled'}</span>
						</li>
					{/each}
				</ul>
			{/if}
		</div>
	{:else if activeTab === 'share-links'}
		<div id="bp-panel-share-links" role="tabpanel" aria-labelledby="bp-tab-share-links" class="space-y-4">
			<form class="flex flex-wrap items-end gap-2" onsubmit={createShareLink}>
				<div>
					<label for="bp-col-id" class="block text-xs mb-1">Collection ID</label>
					<input id="bp-col-id" type="number" class="admin-input w-36" min="1" required bind:value={newShareCollectionId} />
				</div>
				<div class="flex-1 min-w-48">
					<label for="bp-share-label" class="block text-xs mb-1">Label</label>
					<input id="bp-share-label" type="text" class="admin-input w-full" placeholder="Agency review link" required bind:value={newShareLabel} />
				</div>
				<div>
					<label for="bp-share-days" class="block text-xs mb-1">Expires (days)</label>
					<input id="bp-share-days" type="number" class="admin-input w-24" min="1" max="365" bind:value={newShareDays} />
				</div>
				<button type="submit" class="admin-btn admin-btn-primary" disabled={busy}>Create share link</button>
			</form>
			{#if !loaded && busy}
				<p class="text-sm opacity-75" role="status">Loading share links…</p>
			{:else if shareLinks.length === 0}
				<p class="text-sm opacity-75">No share links created yet.</p>
			{:else}
				<ul class="divide-y text-sm">
					{#each shareLinks as link (link.id)}
						<li class="py-2 flex flex-wrap items-center justify-between gap-2">
							<div>
								<strong>{link.label}</strong>
								<span class="font-mono text-xs opacity-75 ml-2">{link.tokenPrefix}…</span>
								<span class="text-xs opacity-75 ml-2">views {link.viewCount}{link.maxViews ? `/${link.maxViews}` : ''} · dl {link.downloadCount}</span>
							</div>
							{#if !link.revokedAt}
								{#if confirmRevokeId === link.id}
									<span class="space-x-2">
										<button type="button" class="text-xs underline text-danger" disabled={busy} aria-label={`Confirm revoke ${link.label}`} onclick={() => revokeShareLink(link.id)}>Confirm revoke</button>
										<button type="button" class="text-xs underline" onclick={() => confirmRevokeId = null}>Cancel</button>
									</span>
								{:else}
									<button type="button" class="text-xs underline text-danger" aria-label={`Revoke share link ${link.label}`} onclick={() => confirmRevokeId = link.id}>Revoke</button>
								{/if}
							{:else}
								<span class="text-xs opacity-60">Revoked</span>
							{/if}
						</li>
					{/each}
				</ul>
			{/if}
		</div>
	{:else}
		<div id="bp-panel-requests" role="tabpanel" aria-labelledby="bp-tab-requests">
			{#if !loaded && busy}
				<p class="text-sm opacity-75" role="status">Loading download requests…</p>
			{:else if requests.length === 0}
				<p class="text-sm opacity-75">No partner download requests yet.</p>
			{:else}
				<ul class="divide-y text-sm">
					{#each requests as req (req.id)}
						<li class="py-2 flex flex-wrap items-center justify-between gap-4">
							<div>
								<strong>{req.requesterName}</strong> ({req.requesterEmail}) — <span class="admin-badge">{req.status}</span>
								<div class="text-xs opacity-75">{req.usageReason}</div>
							</div>
							{#if req.status === 'pending'}
								<div class="space-x-2">
									<button type="button" class="text-xs underline" disabled={busy} aria-label={`Approve download request from ${req.requesterName}`} onclick={() => decideRequest(req.id, 'approve')}>Approve</button>
									{#if confirmRejectId === req.id}
										<button type="button" class="text-xs underline text-danger" disabled={busy} aria-label={`Confirm reject download request from ${req.requesterName}`} onclick={() => decideRequest(req.id, 'reject')}>Confirm reject</button>
										<button type="button" class="text-xs underline" onclick={() => confirmRejectId = null}>Cancel</button>
									{:else}
										<button type="button" class="text-xs underline text-danger" aria-label={`Reject download request from ${req.requesterName}`} onclick={() => confirmRejectId = req.id}>Reject</button>
									{/if}
								</div>
							{/if}
						</li>
					{/each}
				</ul>
			{/if}
		</div>
	{/if}
</div>
