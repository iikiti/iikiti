<script lang="ts">
	import { onMount } from 'svelte';

	export interface Props {
		api: {
			request: (path: string, init?: RequestInit) => Promise<any>;
			apiBase?: string;
			token?: string;
			siteHost?: string;
		};
		screen?: Record<string, unknown>;
		siteId?: number;
	}

	let { api, siteId: initialSiteId }: Props = $props();

	let sites = $state<Array<{ id: number; name: string }>>([]);
	let siteId = $state<number>(initialSiteId ?? 0);
	let loading = $state(true);
	let saving = $state(false);
	let error = $state('');
	let notice = $state('');

	let anonymousAccess = $state(false);
	let previewOriginsText = $state('');
	let previewUrlTemplate = $state('');
	let corsAllowedOriginsText = $state('');

	let tokens = $state<Array<{ id: number; label: string; expiresAt: string | null; active: boolean }>>([]);
	let newTokenLabel = $state('');
	let createdToken = $state<string | null>(null);

	let targets = $state<Array<{ id: number; name: string; mode: string; provider: string; enabled: boolean; autoTriggerOnPublish: boolean }>>([]);
	let builds = $state<Array<{ id: number; targetId: number; status: string; triggerSource: string; pageCount: number; assetCount: number; artifactPath: string | null; createdAt: string }>>([]);

	let newTargetName = $state('');
	let newTargetMode = $state<'static_bundle' | 'jamstack_webhook'>('static_bundle');
	let newTargetProvider = $state('local');
	let newTargetWebhookUrl = $state('');
	let newTargetAutoTrigger = $state(false);

	function formatError(err: unknown, fallback: string): string {
		if (err && typeof err === 'object' && 'message' in err && typeof (err as { message: unknown }).message === 'string') {
			return (err as { message: string }).message;
		}
		return fallback;
	}

	async function loadSites(): Promise<void> {
		try {
			const res = await api.request('/sites');
			const items = Array.isArray(res?.member) ? res.member : (Array.isArray(res?.items) ? res.items : (Array.isArray(res) ? res : []));
			sites = items
				.map((s: Record<string, unknown>) => ({ id: Number(s.id ?? 0), name: String(s.name ?? s.domain ?? `Site #${s.id}`) }))
				.filter((s: { id: number }) => s.id > 0);
			if (!siteId && sites.length > 0) {
				siteId = sites[0]!.id;
			}
		} catch (e) {
			error = formatError(e, 'Failed to load sites.');
		}
	}

	async function loadAll(): Promise<void> {
		if (!siteId) {
			loading = false;
			return;
		}
		loading = true;
		error = '';
		try {
			const [s, t, tg, b] = await Promise.all([
				api.request(`/site/${siteId}/delivery-settings`),
				api.request(`/site/${siteId}/delivery-tokens`),
				api.request(`/site/${siteId}/static-export/targets`),
				api.request(`/site/${siteId}/static-export/builds`),
			]);
			anonymousAccess = Boolean(s?.anonymousAccess);
			previewOriginsText = Array.isArray(s?.previewOrigins) ? s.previewOrigins.join('\n') : '';
			previewUrlTemplate = typeof s?.previewUrlTemplate === 'string' ? s.previewUrlTemplate : '';
			corsAllowedOriginsText = Array.isArray(s?.corsAllowedOrigins) ? s.corsAllowedOrigins.join('\n') : '';
			tokens = Array.isArray(t?.items) ? t.items : [];
			targets = Array.isArray(tg?.items) ? tg.items : [];
			builds = Array.isArray(b?.items) ? b.items : [];
		} catch (e) {
			error = formatError(e, 'Failed to load delivery configuration.');
		} finally {
			loading = false;
		}
	}

	async function saveSettings(): Promise<void> {
		if (!siteId) return;
		saving = true;
		notice = '';
		error = '';
		const splitLines = (text: string) => text.split('\n').map((l) => l.trim()).filter(Boolean);
		try {
			await api.request(`/site/${siteId}/delivery-settings`, {
				method: 'PUT',
				body: JSON.stringify({
					anonymousAccess,
					previewOrigins: splitLines(previewOriginsText),
					previewUrlTemplate: previewUrlTemplate.trim() || null,
					corsAllowedOrigins: splitLines(corsAllowedOriginsText),
				}),
			});
			notice = 'Delivery settings saved.';
		} catch (e) {
			error = formatError(e, 'Failed to save delivery settings.');
		} finally {
			saving = false;
		}
	}

	async function createToken(): Promise<void> {
		if (!siteId || !newTokenLabel.trim()) return;
		saving = true;
		error = '';
		createdToken = null;
		try {
			const data = await api.request(`/site/${siteId}/delivery-tokens`, {
				method: 'POST',
				body: JSON.stringify({ label: newTokenLabel.trim() }),
			});
			createdToken = typeof data?.token === 'string' ? data.token : null;
			newTokenLabel = '';
			await loadAll();
		} catch (e) {
			error = formatError(e, 'Failed to create token.');
		} finally {
			saving = false;
		}
	}

	async function revokeToken(tokenId: number): Promise<void> {
		if (!siteId || !confirm('Revoke this delivery token? Clients using it will immediately lose access.')) return;
		error = '';
		try {
			await api.request(`/site/${siteId}/delivery-tokens/${tokenId}`, { method: 'DELETE' });
			await loadAll();
		} catch (e) {
			error = formatError(e, 'Failed to revoke token.');
		}
	}

	async function createTarget(): Promise<void> {
		if (!siteId || !newTargetName.trim()) return;
		saving = true;
		error = '';
		notice = '';
		try {
			await api.request(`/site/${siteId}/static-export/targets`, {
				method: 'POST',
				body: JSON.stringify({
					name: newTargetName.trim(),
					mode: newTargetMode,
					provider: newTargetProvider,
					enabled: true,
					autoTriggerOnPublish: newTargetAutoTrigger,
					webhookUrl: newTargetMode === 'jamstack_webhook' && newTargetWebhookUrl.trim() ? newTargetWebhookUrl.trim() : undefined,
				}),
			});
			newTargetName = '';
			newTargetWebhookUrl = '';
			notice = 'Static export target created.';
			await loadAll();
		} catch (e) {
			error = formatError(e, 'Failed to create static export target.');
		} finally {
			saving = false;
		}
	}

	async function deleteTarget(targetId: number): Promise<void> {
		if (!siteId || !confirm('Delete this static export target?')) return;
		error = '';
		try {
			await api.request(`/site/${siteId}/static-export/targets/${targetId}`, { method: 'DELETE' });
			await loadAll();
		} catch (e) {
			error = formatError(e, 'Failed to delete target.');
		}
	}

	async function triggerTarget(targetId: number): Promise<void> {
		if (!siteId) return;
		notice = '';
		error = '';
		try {
			await api.request(`/site/${siteId}/static-export/targets/${targetId}/trigger`, { method: 'POST' });
			notice = 'Export queued.';
			await loadAll();
		} catch (e) {
			error = formatError(e, 'Failed to trigger export.');
		}
	}

	async function downloadArchive(buildId: number): Promise<void> {
		error = '';
		try {
			const headers: Record<string, string> = {};
			if (api.token) headers['X-AUTH-TOKEN'] = api.token;
			if (api.siteHost) headers['X-SITE-HOST'] = api.siteHost;
			const base = (api.apiBase ?? '/api').replace(/\/+$/, '');
			const res = await fetch(`${base}/site/${siteId}/static-export/builds/${buildId}/download`, { headers });
			if (!res.ok) {
				error = `Failed to download archive (HTTP ${res.status}).`;
				return;
			}
			const blob = await res.blob();
			const url = URL.createObjectURL(blob);
			const link = document.createElement('a');
			link.href = url;
			link.download = `iikiti-static-export-${siteId}-${buildId}.tar.gz`;
			document.body.appendChild(link);
			link.click();
			link.remove();
			URL.revokeObjectURL(url);
		} catch (e) {
			error = formatError(e, 'Failed to download archive.');
		}
	}

	onMount(async () => {
		if (!siteId) {
			await loadSites();
		}
		await loadAll();
	});
</script>

<section class="p-6 space-y-6">
	<div class="flex items-center justify-between gap-4">
		<h1 class="text-2xl font-semibold text-text">Headless Delivery &amp; Static Export</h1>
		{#if sites.length > 1}
			<label class="text-sm flex items-center gap-2">
				<span>Site:</span>
				<select
					class="rounded border border-border bg-surface px-2 py-1 text-sm"
					bind:value={siteId}
					onchange={() => void loadAll()}
				>
					{#each sites as s (s.id)}
						<option value={s.id}>{s.name}</option>
					{/each}
				</select>
			</label>
		{/if}
	</div>

	{#if error}
		<div class="rounded border border-red-400/50 bg-red-500/10 p-3 text-sm text-red-700" role="alert">{error}</div>
	{/if}
	{#if notice}
		<div class="rounded border border-emerald-400/50 bg-emerald-500/10 p-3 text-sm text-emerald-700" role="status">{notice}</div>
	{/if}

	{#if loading}
		<p class="text-sm text-muted">Loading delivery configuration…</p>
	{:else if !siteId}
		<p class="text-sm text-muted">No site available.</p>
	{:else}
		<div class="space-y-4 rounded border border-border bg-surface p-4">
			<h2 class="text-lg font-medium">Delivery Settings &amp; Preview Origins</h2>
			<label class="flex items-center gap-2 text-sm">
				<input type="checkbox" bind:checked={anonymousAccess} />
				Allow anonymous read-only Delivery API access
			</label>
			<label class="block text-sm">
				<span class="font-medium">Preview Origins (one per line, https:// required in prod)</span>
				<textarea class="mt-1 w-full rounded border border-border bg-bg p-2 font-mono text-xs" rows="3" bind:value={previewOriginsText}></textarea>
			</label>
			<label class="block text-sm">
				<span class="font-medium">Preview URL Template</span>
				<input type="text" class="mt-1 w-full rounded border border-border bg-bg p-2 font-mono text-xs" placeholder="https://preview.example.com/{path}" bind:value={previewUrlTemplate} />
			</label>
			<label class="block text-sm">
				<span class="font-medium">CORS Allowed Origins (one per line)</span>
				<textarea class="mt-1 w-full rounded border border-border bg-bg p-2 font-mono text-xs" rows="3" bind:value={corsAllowedOriginsText}></textarea>
			</label>
			<button type="button" class="admin-btn admin-btn-md" disabled={saving} onclick={saveSettings}>Save Settings</button>
		</div>

		<div class="space-y-4 rounded border border-border bg-surface p-4">
			<h2 class="text-lg font-medium">Delivery Tokens (<code>dlv_*</code>)</h2>
			<div class="flex gap-2">
				<input
					type="text"
					aria-label="New delivery token label"
					class="flex-1 rounded border border-border bg-bg p-2 text-sm"
					placeholder="Token label (e.g. Next.js production)"
					bind:value={newTokenLabel}
				/>
				<button type="button" class="admin-btn admin-btn-md" disabled={saving} onclick={createToken}>Create Token</button>
			</div>
			{#if createdToken}
				<div class="rounded border border-amber-400/50 bg-amber-500/10 p-3 text-xs font-mono break-all">
					Copy now (shown once): {createdToken}
				</div>
			{/if}
			<ul class="divide-y divide-border text-sm">
				{#each tokens as tok (tok.id)}
					<li class="flex items-center justify-between py-2">
						<span>{tok.label} <span class="text-xs text-muted">({tok.active ? 'active' : 'revoked/expired'})</span></span>
						{#if tok.active}
							<button type="button" class="text-xs text-red-700 underline" onclick={() => revokeToken(tok.id)}>Revoke</button>
						{/if}
					</li>
				{/each}
			</ul>
		</div>

		<div class="space-y-4 rounded border border-border bg-surface p-4">
			<h2 class="text-lg font-medium">Static Export Targets &amp; Deploy Hooks</h2>
			<div class="grid gap-2 md:grid-cols-4">
				<input type="text" aria-label="Target name" class="rounded border border-border bg-bg p-2 text-sm" placeholder="Target name" bind:value={newTargetName} />
				<select aria-label="Target mode" class="rounded border border-border bg-bg p-2 text-sm" bind:value={newTargetMode}>
					<option value="static_bundle">Static HTML Bundle</option>
					<option value="jamstack_webhook">JAMstack Deploy Hook</option>
				</select>
				<select aria-label="Target provider" class="rounded border border-border bg-bg p-2 text-sm" bind:value={newTargetProvider}>
					<option value="local">Local</option>
					<option value="vercel">Vercel</option>
					<option value="netlify">Netlify</option>
					<option value="cloudflare">Cloudflare</option>
					<option value="github">GitHub Actions</option>
					<option value="custom">Custom (Signed)</option>
				</select>
				<button type="button" class="admin-btn admin-btn-md" disabled={saving} onclick={createTarget}>Add Target</button>
			</div>
			{#if newTargetMode === 'jamstack_webhook' && newTargetProvider !== 'github'}
				<input type="url" aria-label="Deploy hook URL" class="w-full rounded border border-border bg-bg p-2 font-mono text-xs" placeholder="https://api.vercel.com/v1/integrations/deploy/..." bind:value={newTargetWebhookUrl} />
			{/if}
			<label class="flex items-center gap-2 text-xs">
				<input type="checkbox" bind:checked={newTargetAutoTrigger} />
				Auto-trigger on publish/unpublish/release (debounced)
			</label>
			{#if targets.length === 0}
				<p class="text-sm text-muted">No static export targets configured yet.</p>
			{:else}
				<ul class="divide-y divide-border text-sm">
					{#each targets as t (t.id)}
						<li class="flex items-center justify-between gap-2 py-2">
							<span><strong>{t.name}</strong> — {t.mode} ({t.provider})</span>
							<div class="flex items-center gap-2">
								<button type="button" class="rounded border border-border px-3 py-1 text-xs font-medium" disabled={!t.enabled} onclick={() => triggerTarget(t.id)}>Trigger</button>
								<button type="button" class="text-xs text-red-700 underline" onclick={() => deleteTarget(t.id)}>Delete</button>
							</div>
						</li>
					{/each}
				</ul>
			{/if}
			{#if builds.length > 0}
				<h3 class="pt-2 text-sm font-medium">Recent Builds</h3>
				<table class="w-full text-left text-xs">
					<thead>
						<tr class="border-b border-border">
							<th class="py-1">ID</th>
							<th class="py-1">Status</th>
							<th class="py-1">Trigger</th>
							<th class="py-1">Pages</th>
							<th class="py-1">Assets</th>
							<th class="py-1">Artifact</th>
						</tr>
					</thead>
					<tbody>
						{#each builds as b (b.id)}
							<tr class="border-b border-border">
								<td class="py-1">#{b.id}</td>
								<td class="py-1">{b.status}</td>
								<td class="py-1">{b.triggerSource}</td>
								<td class="py-1">{b.pageCount}</td>
								<td class="py-1">{b.assetCount}</td>
								<td class="py-1">
									{#if b.artifactPath && b.artifactPath.endsWith('.tar.gz')}
										<button type="button" class="underline" onclick={() => downloadArchive(b.id)}>Download</button>
									{:else}
										—
									{/if}
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			{/if}
		</div>
	{/if}
</section>
