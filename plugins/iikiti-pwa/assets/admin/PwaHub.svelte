<script lang="ts">
	import { onMount } from 'svelte';
	import { PipelineLinkCard } from '@iikiti/admin';

	interface ApiClientLike {
		get<T = unknown>(path: string): Promise<T>;
		post<T = unknown>(path: string, body?: unknown): Promise<T>;
	}

	interface PwaStatus {
		siteId: number;
		pluginActive: boolean;
		enabled: boolean;
		offlineEnabled: boolean;
		preset: string;
		cacheVersion: number;
		checks: {
			https: boolean;
			intranetBlocked: boolean;
			manifestConfigured: boolean;
			iconsValid: boolean;
			iconCount: number;
			serviceWorkerState: string;
			serviceWorkerActive: boolean;
			offlinePageReachable: boolean;
		};
	}

	let { api }: { api?: ApiClientLike } = $props();

	let status = $state<PwaStatus | null>(null);
	let loading = $state(true);
	let bumping = $state(false);
	let message = $state('');
	let error = $state('');

	async function loadStatus() {
		loading = true;
		error = '';
		try {
			if (api) {
				status = await api.get<PwaStatus>('/api/admin/plugins/iikiti-pwa/status');
				return;
			}
			const res = await fetch('/api/admin/plugins/iikiti-pwa/status', { credentials: 'same-origin' });
			if (!res.ok) {
				const errBody = (await res.json().catch(() => ({}))) as { error?: string };
				error = errBody.error || 'Failed to load PWA status.';
				return;
			}
			status = (await res.json()) as PwaStatus;
		} catch (e) {
			error = e instanceof Error && e.message ? e.message : 'Network error loading PWA status.';
		} finally {
			loading = false;
		}
	}

	async function bumpCache() {
		bumping = true;
		message = '';
		error = '';
		try {
			let data: { cacheVersion?: number; error?: string };
			if (api) {
				data = await api.post<{ cacheVersion?: number; error?: string }>('/api/admin/plugins/iikiti-pwa/cache/bump', {});
			} else {
				const res = await fetch('/api/admin/plugins/iikiti-pwa/cache/bump', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
				});
				data = (await res.json().catch(() => ({}))) as { cacheVersion?: number; error?: string };
				if (!res.ok) {
					error = data.error || 'Failed to bump cache version.';
					return;
				}
			}
			message = `Cache version bumped to v${data.cacheVersion ?? ''}.`;
			await loadStatus();
		} catch (e) {
			error = e instanceof Error && e.message ? e.message : 'Network error bumping cache version.';
		} finally {
			bumping = false;
		}
	}

	onMount(() => {
		void loadStatus();
	});
</script>

<div class="space-y-6 p-6" aria-busy={loading || bumping}>
	<div class="flex flex-wrap items-center justify-between gap-4">
		<div>
			<h1 class="text-2xl font-semibold text-text">PWA &amp; Offline Mode</h1>
			<p class="text-sm text-text-muted">Manage Web App Manifest, install prompt, caching presets, and offline fallback for this site.</p>
		</div>
		<div class="flex flex-wrap gap-2">
			<a class="admin-btn admin-btn-secondary" href="#/settings?namespace=plugin.iikiti-pwa">Open Settings</a>
			<a class="admin-btn admin-btn-secondary" href="/manifest.webmanifest" target="_blank" rel="noopener">Manifest</a>
			<a class="admin-btn admin-btn-secondary" href="/_pwa/offline" target="_blank" rel="noopener">Offline Preview</a>
			<button
				type="button"
				class="admin-btn admin-btn-primary"
				disabled={bumping || !status || !status.pluginActive}
				onclick={bumpCache}
			>
				{bumping ? 'Bumping…' : 'Bump Cache Version'}
			</button>
		</div>
	</div>

	{#if message}
		<div class="rounded border border-success/40 bg-success-subtle px-4 py-2 text-sm text-text" role="status" aria-live="polite">{message}</div>
	{/if}
	{#if error}
		<div class="rounded border border-danger/40 bg-danger-subtle px-4 py-2 text-sm text-text" role="alert">
			<span>{error}</span>
			{#if !loading && !status}
				<button type="button" class="admin-btn admin-btn-secondary ml-3" onclick={loadStatus}>Retry</button>
			{/if}
		</div>
	{/if}

	{#if loading}
		<p class="text-sm text-text-muted">Loading PWA status…</p>
	{:else if status}
		<div class="flex flex-wrap gap-2">
			<span class="admin-badge {status.pluginActive ? 'admin-badge-success' : 'admin-badge-warning'}">
				Plugin: {status.pluginActive ? 'Active' : 'Inactive'}
			</span>
			<span class="admin-badge {status.enabled ? 'admin-badge-success' : 'admin-badge-warning'}">
				PWA: {status.enabled ? 'Enabled' : 'Disabled'}
			</span>
			<span class="admin-badge {status.offlineEnabled ? 'admin-badge-success' : 'admin-badge-info'}">
				Offline: {status.offlineEnabled ? 'Enabled' : 'Disabled'}
			</span>
		</div>

		<div class="grid gap-4 md:grid-cols-3">
			<div class="admin-card p-4">
				<div class="text-xs uppercase text-text-muted">Cache Version</div>
				<div class="mt-1 text-2xl font-semibold text-text">v{status.cacheVersion}</div>
			</div>
			<div class="admin-card p-4">
				<div class="text-xs uppercase text-text-muted">Caching Preset</div>
				<div class="mt-1 text-2xl font-semibold text-text">{status.preset}</div>
			</div>
			<div class="admin-card p-4">
				<div class="text-xs uppercase text-text-muted">Service Worker</div>
				<div class="mt-1 text-2xl font-semibold text-text">{status.checks.serviceWorkerState}</div>
			</div>
		</div>

		<div class="admin-card p-4">
			<h2 class="mb-3 text-lg font-medium text-text">Installability &amp; Safety Checklist</h2>
			<ul class="space-y-2 text-sm text-text">
				<li class="flex items-center gap-2">
					<span class="admin-badge {status.checks.https ? 'admin-badge-success' : 'admin-badge-warning'}">{status.checks.https ? 'OK' : 'WARN'}</span>
					HTTPS connection
				</li>
				<li class="flex items-center gap-2">
					<span class="admin-badge {status.checks.intranetBlocked ? 'admin-badge-danger' : 'admin-badge-success'}">{status.checks.intranetBlocked ? 'BLOCKED' : 'OK'}</span>
					Public site (intranet disables offline caching automatically)
				</li>
				<li class="flex items-center gap-2">
					<span class="admin-badge {status.checks.manifestConfigured ? 'admin-badge-success' : 'admin-badge-warning'}">{status.checks.manifestConfigured ? 'OK' : 'WARN'}</span>
					Manifest name configured
				</li>
				<li class="flex items-center gap-2">
					<span class="admin-badge {status.checks.iconsValid ? 'admin-badge-success' : 'admin-badge-warning'}">{status.checks.iconsValid ? 'OK' : 'WARN'}</span>
					Deliverable manifest icons ({status.checks.iconCount})
				</li>
				<li class="flex items-center gap-2">
					<span class="admin-badge {status.checks.serviceWorkerActive ? 'admin-badge-success' : 'admin-badge-info'}">{status.checks.serviceWorkerActive ? 'OK' : 'INFO'}</span>
					Composed Service Worker active
				</li>
				<li class="flex items-center gap-2">
					<span class="admin-badge {status.checks.offlinePageReachable ? 'admin-badge-success' : 'admin-badge-warning'}">{status.checks.offlinePageReachable ? 'OK' : 'WARN'}</span>
					Offline fallback endpoint enabled
				</li>
			</ul>
		</div>

		<PipelineLinkCard contextType="pwa_hub" contextId={String(status.siteId)} />
	{/if}
</div>
