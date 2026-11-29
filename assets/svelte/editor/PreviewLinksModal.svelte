<script lang="ts">
	import { onMount } from 'svelte';
	import {
		previewLinksModalOpen,
		publishingConfig,
		apiToken,
		authHeader,
		notifications,
	} from './state';

	interface PreviewLinkItem {
		tokenId: string;
		mode: string;
		label: string;
		url: string;
		expiresAt: string;
		previewAt: string | null;
		revisionNumber: number | null;
		accessCount: number;
		maxViews: number | null;
		active: boolean;
	}

	let links = $state<PreviewLinkItem[]>([]);
	let loading = $state(false);
	let creating = $state(false);
	let mode = $state<'draft' | 'revision' | 'scheduled'>('draft');
	let label = $state('');
	let ttlHours = $state(72);
	let previewAt = $state('');
	let revisionNumber = $state('');
	let maxViews = $state('');

	const endpoint = $derived($publishingConfig?.endpoints?.previewLinks || '');
	const tokenBase = $derived($publishingConfig?.endpoints?.previewLinkTokenBase || '/api/content/previews/token');

	async function loadLinks() {
		if (!endpoint) return;
		loading = true;
		try {
			const res = await fetch(endpoint, {
				credentials: 'same-origin',
				headers: { ...authHeader($apiToken) },
			});
			const data = await res.json().catch(() => ({}));
			if (res.ok && Array.isArray(data.links)) {
				links = data.links;
			}
		} finally {
			loading = false;
		}
	}

	onMount(() => {
		loadLinks();
	});

	async function createLink(event: Event) {
		event.preventDefault();
		if (!endpoint || creating) return;
		creating = true;
		try {
			const body: Record<string, unknown> = {
				mode,
				label: label.trim(),
				ttlSeconds: Math.max(60, Number(ttlHours || 72) * 3600),
			};
			if (mode === 'revision' && revisionNumber) {
				body.revisionNumber = Number(revisionNumber);
			}
			if (mode === 'scheduled' && previewAt) {
				body.previewAt = new Date(previewAt).toISOString();
			}
			if (maxViews && Number(maxViews) > 0) {
				body.maxViews = Number(maxViews);
			}

			const res = await fetch(endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', ...authHeader($apiToken) },
				body: JSON.stringify(body),
			});
			const data = await res.json().catch(() => ({}));
			if (!res.ok) {
				notifications.notify({ message: data.error ? String(data.error) : 'Could not create preview link', type: 'error' });
				return;
			}
			label = '';
			await loadLinks();
			notifications.notify({ message: 'Preview link created', type: 'success' });
		} finally {
			creating = false;
		}
	}

	async function revokeLink(tokenId: string) {
		const res = await fetch(`${tokenBase}/${encodeURIComponent(tokenId)}`, {
			method: 'DELETE',
			credentials: 'same-origin',
			headers: { ...authHeader($apiToken) },
		});
		if (res.ok) {
			await loadLinks();
			notifications.notify({ message: 'Preview link revoked', type: 'info' });
		}
	}

	async function revokeAllLinks() {
		if (!endpoint) return;
		const res = await fetch(endpoint, {
			method: 'DELETE',
			credentials: 'same-origin',
			headers: { ...authHeader($apiToken) },
		});
		if (res.ok) {
			await loadLinks();
			notifications.notify({ message: 'All preview links revoked', type: 'info' });
		}
	}

	async function copyUrl(url: string) {
		try {
			await navigator.clipboard.writeText(url);
			notifications.notify({ message: 'Preview URL copied to clipboard', type: 'success' });
		} catch {
			notifications.notify({ message: url, type: 'info' });
		}
	}
</script>

<div class="iikiti-preview-modal-backdrop" role="dialog" aria-modal="true" aria-label="Shareable preview links">
	<div class="iikiti-preview-modal">
		<div class="iikiti-preview-modal__header">
			<h2>Shareable Preview Links</h2>
			<button type="button" onclick={() => previewLinksModalOpen.set(false)} aria-label="Close">✕</button>
		</div>

		<form class="iikiti-preview-modal__form" onsubmit={createLink}>
			<div class="iikiti-preview-modal__grid">
				<label>
					Mode
					<select bind:value={mode}>
						<option value="draft">Current draft</option>
						<option value="revision">Specific revision</option>
						<option value="scheduled">Scheduled time-travel</option>
					</select>
				</label>
				<label>
					Expires in (hours)
					<input type="number" min="1" max="720" bind:value={ttlHours} />
				</label>
				<label>
					Reviewer label
					<input type="text" bind:value={label} placeholder="e.g. Legal review" />
				</label>
				<label>
					Max views (optional)
					<input type="number" min="1" bind:value={maxViews} placeholder="Unlimited" />
				</label>
				{#if mode === 'revision'}
					<label>
						Revision #
						<input type="number" min="1" bind:value={revisionNumber} required />
					</label>
				{/if}
				{#if mode === 'scheduled'}
					<label>
						Preview at
						<input type="datetime-local" bind:value={previewAt} required />
					</label>
				{/if}
			</div>
			<div class="iikiti-preview-modal__actions">
				<button type="submit" class="iikiti-preview-modal__primary" disabled={creating}>
					{creating ? 'Creating…' : 'Create preview link'}
				</button>
				{#if links.length > 0}
					<button type="button" onclick={revokeAllLinks}>Revoke all</button>
				{/if}
			</div>
		</form>

		<div class="iikiti-preview-modal__list">
			{#if loading}
				<p>Loading links…</p>
			{:else if links.length === 0}
				<p>No active preview links for this item.</p>
			{:else}
				{#each links as link (link.tokenId)}
					<div class="iikiti-preview-modal__item">
						<div>
							<strong>{link.label || `${link.mode} preview`}</strong>
							<div class="iikiti-preview-modal__meta">
								Mode: {link.mode} · Expires: {new Date(link.expiresAt).toLocaleString()} · Views: {link.accessCount}{link.maxViews ? `/${link.maxViews}` : ''}
							</div>
						</div>
						<div class="iikiti-preview-modal__item-actions">
							<button type="button" onclick={() => copyUrl(link.url)}>Copy URL</button>
							<button type="button" onclick={() => revokeLink(link.tokenId)}>Revoke</button>
						</div>
					</div>
				{/each}
			{/if}
		</div>
	</div>
</div>

<style>
	.iikiti-preview-modal-backdrop {
		position: fixed;
		inset: 0;
		z-index: var(--iikiti-z-modal, 1200);
		background: rgba(0, 0, 0, 0.5);
		display: flex;
		align-items: center;
		justify-content: center;
		padding: 16px;
	}
	.iikiti-preview-modal {
		width: 100%;
		max-width: 640px;
		max-height: 85vh;
		overflow-y: auto;
		background: var(--ik-panel-bg, #fff);
		color: var(--ik-panel-text, #1f2937);
		border-radius: 10px;
		padding: 18px;
		box-shadow: 0 20px 50px rgba(0, 0, 0, 0.25);
		display: flex;
		flex-direction: column;
		gap: 14px;
	}
	.iikiti-preview-modal__header {
		display: flex;
		justify-content: space-between;
		align-items: center;
	}
	.iikiti-preview-modal__header h2 {
		margin: 0;
		font-size: 1.1rem;
	}
	.iikiti-preview-modal__grid {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
		gap: 10px;
	}
	.iikiti-preview-modal__grid label {
		display: flex;
		flex-direction: column;
		gap: 4px;
		font-size: 0.85rem;
		font-weight: 600;
	}
	.iikiti-preview-modal__grid input,
	.iikiti-preview-modal__grid select {
		padding: 6px 8px;
		border: 1px solid var(--ik-panel-border, #d1d5db);
		border-radius: 6px;
		font: inherit;
	}
	.iikiti-preview-modal__actions,
	.iikiti-preview-modal__item-actions {
		display: flex;
		gap: 8px;
		margin-top: 10px;
	}
	.iikiti-preview-modal__primary {
		background: var(--ik-accent, #945231);
		color: #fff;
		border: 0;
		padding: 7px 14px;
		border-radius: 6px;
		cursor: pointer;
	}
	.iikiti-preview-modal__item {
		display: flex;
		justify-content: space-between;
		align-items: center;
		gap: 12px;
		padding: 10px 0;
		border-top: 1px solid var(--ik-panel-border, #e5e7eb);
	}
	.iikiti-preview-modal__meta {
		font-size: 0.8rem;
		opacity: 0.75;
	}
</style>
