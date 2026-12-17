<script lang="ts">
	import { onMount } from 'svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import PluginTrustBadges from './plugins/PluginTrustBadges.svelte';
	import PluginInstallPreviewModal from './plugins/PluginInstallPreviewModal.svelte';
	import type { PluginMarketplaceItem, PluginMarketplaceMeta } from '$types/index';

	interface Props {
		api: any;
		debug?: boolean;
	}

	let { api, debug = false }: Props = $props();

	let items: PluginMarketplaceItem[] = $state([]);
	let meta: PluginMarketplaceMeta | null = $state(null);
	let loading = $state(true);
	let error: string | null = $state(null);
	let statusMessage: string | null = $state(null);

	let query = $state('');
	let kind: 'all' | 'plugin' | 'theme' = $state('all');
	let category = $state('');
	let statusFilter: 'all' | 'available' | 'installed' | 'updates' = $state('all');
	let page = $state(1);

	let previewTarget: { slug: string; version: string | null; mode: 'install' | 'update' | 'enable' } | null = $state(null);
	let requestSeq = 0;

	async function load() {
		const seq = ++requestSeq;
		loading = true;
		error = null;
		try {
			const params = new URLSearchParams();
			if (query.trim()) params.set('q', query.trim());
			if (kind !== 'all') params.set('kind', kind);
			if (category) params.set('category', category);
			if (statusFilter !== 'all') params.set('status', statusFilter);
			params.set('page', String(page));
			params.set('itemsPerPage', '24');

			const res = await api.request(`/admin/plugins/marketplace?${params.toString()}`);
			if (seq !== requestSeq) return;
			items = Array.isArray(res?.items) ? res.items : [];
			meta = res?.meta ?? null;
		} catch (e: any) {
			if (seq !== requestSeq) return;
			const body = e?.body ?? null;
			error = body?.message ?? body?.detail ?? e?.message ?? 'Failed to load plugin marketplace.';
		} finally {
			if (seq === requestSeq) {
				loading = false;
			}
		}
	}

	function handleSearchSubmit(e: Event) {
		e.preventDefault();
		page = 1;
		load();
	}

	function setKind(next: 'all' | 'plugin' | 'theme') {
		kind = next;
		page = 1;
		load();
	}

	function setStatus(next: 'all' | 'available' | 'installed' | 'updates') {
		statusFilter = next;
		page = 1;
		load();
	}

	function setCategory(next: string) {
		category = next;
		page = 1;
		load();
	}

	function openPreview(slug: string, version: string | null, mode: 'install' | 'update' | 'enable') {
		statusMessage = null;
		previewTarget = { slug, version, mode };
	}

	function handleInstallSuccess(message: string) {
		previewTarget = null;
		statusMessage = message;
		load();
	}

	onMount(load);
</script>

<PageHeader
	title="Plugin & Theme Marketplace"
	description="Browse verified plugins and themes, inspect permissions, privacy, and dry-run DB migrations before installing."
/>

<div class="space-y-4">
	{#if statusMessage}
		<div class="p-3 rounded-lg bg-success-subtle text-success text-sm">{statusMessage}</div>
	{/if}

	{#if meta && !meta.storeOnline}
		<div class="p-3 rounded-lg border border-warning bg-warning-subtle text-warning text-sm" data-testid="offline-banner">
			<strong>Remote store offline:</strong> Showing installed and core-bundled plugins & themes.
			{#if meta.storeError}
				<span class="block text-xs mt-1">{meta.storeError}</span>
			{/if}
		</div>
	{/if}

	<div class="flex flex-wrap items-center justify-between gap-3">
		<form class="flex items-center gap-2 flex-1 min-w-[240px]" onsubmit={handleSearchSubmit}>
			<input
				type="search"
				class="flex-1 px-3 py-2 rounded-lg border border-border bg-surface text-sm"
				placeholder="Search plugins and themes…"
				bind:value={query}
			/>
			<button type="submit" class="px-4 py-2 rounded-lg bg-primary text-white text-sm font-medium">Search</button>
		</form>

		<div class="flex items-center gap-1 rounded-lg border border-border p-1 bg-surface text-sm">
			<button type="button" class="px-3 py-1 rounded-md {kind === 'all' ? 'bg-primary text-white' : 'text-text-muted'}" onclick={() => setKind('all')}>All</button>
			<button type="button" class="px-3 py-1 rounded-md {kind === 'plugin' ? 'bg-primary text-white' : 'text-text-muted'}" onclick={() => setKind('plugin')}>Plugins</button>
			<button type="button" class="px-3 py-1 rounded-md {kind === 'theme' ? 'bg-primary text-white' : 'text-text-muted'}" onclick={() => setKind('theme')}>Themes</button>
		</div>

		<select
			class="px-3 py-2 rounded-lg border border-border bg-surface text-sm"
			aria-label="Filter by status"
			value={statusFilter}
			onchange={(e) => setStatus((e.currentTarget as HTMLSelectElement).value as any)}
		>
			<option value="all">All Statuses</option>
			<option value="available">Available</option>
			<option value="installed">Installed</option>
			<option value="updates">Updates Available</option>
		</select>
	</div>

	{#if (meta?.categories ?? []).length > 0}
		<div class="flex flex-wrap gap-1.5 text-xs">
			<button
				type="button"
				class="px-2.5 py-1 rounded-full border {category === '' ? 'bg-primary text-white border-primary' : 'border-border text-text-muted'}"
				onclick={() => setCategory('')}
			>
				All categories
			</button>
			{#each meta?.categories ?? [] as cat}
				<button
					type="button"
					class="px-2.5 py-1 rounded-full border {category === cat ? 'bg-primary text-white border-primary' : 'border-border text-text-muted'}"
					onclick={() => setCategory(cat)}
				>
					{cat}
				</button>
			{/each}
		</div>
	{/if}

	{#if error}
		<div class="p-3 bg-danger-subtle text-danger rounded-lg text-sm">{error}</div>
	{:else if loading}
		<LoadingState label="Loading marketplace catalog…" />
	{:else if items.length === 0}
		<div class="p-8 text-center text-text-muted border border-border rounded-xl">
			No plugins or themes match your current filters.
		</div>
	{:else}
		<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
			{#each items as item (item.slug)}
				<article class="flex flex-col justify-between p-4 rounded-xl border border-border bg-surface space-y-3">
					<div class="space-y-2">
						<div class="flex items-start justify-between gap-2">
							<div>
								<h3 class="font-semibold text-text">{item.name}</h3>
								<div class="text-xs text-text-muted">
									<code>{item.slug}</code> · v{item.installed ? item.installedVersion : item.latestVersion}
									{#if item.updateAvailable}
										<span class="ml-1 text-primary font-medium">→ v{item.latestVersion}</span>
									{/if}
								</div>
							</div>
						</div>

						<PluginTrustBadges
							kind={item.kind}
							state={item.state}
							source={item.source}
							builtIn={item.builtIn}
							verifiedSignature={item.verifiedSignature}
						/>

						<p class="text-sm text-text-muted line-clamp-3">{item.description || 'No description provided.'}</p>

						{#if item.blockReason}
							<p class="text-xs text-danger">{item.blockReason}</p>
						{/if}
					</div>

					<div class="pt-3 border-t border-border flex items-center justify-between gap-2">
						{#if item.updateAvailable}
							<button
								type="button"
								class="px-3 py-1.5 rounded-lg bg-primary text-white text-xs font-medium disabled:opacity-50"
								disabled={!item.canInstall}
								onclick={() => openPreview(item.slug, item.latestVersion, 'update')}
							>
								Preview Update
							</button>
						{:else if item.installed}
							<div class="flex items-center gap-2">
								<span class="text-xs font-medium text-success">{item.active ? 'Active' : 'Installed'}</span>
								<a
									href={`#/settings?scope=site&namespace=plugin.${encodeURIComponent(item.slug)}`}
									class="px-3 py-1.5 rounded-lg border border-border text-xs"
								>
									Configure
								</a>
							</div>
						{:else}
							<button
								type="button"
								class="px-3 py-1.5 rounded-lg bg-primary text-white text-xs font-medium disabled:opacity-50"
								disabled={!item.canInstall}
								onclick={() => openPreview(item.slug, item.latestVersion, 'install')}
							>
								Preview & Install
							</button>
						{/if}
					</div>
				</article>
			{/each}
		</div>

		{#if meta && meta.total > meta.itemsPerPage}
			<div class="flex items-center justify-between pt-2 text-sm">
				<span class="text-text-muted">Page {meta.page} of {Math.ceil(meta.total / meta.itemsPerPage)} ({meta.total} total)</span>
				<div class="flex gap-2">
					<button type="button" class="px-3 py-1 rounded border border-border disabled:opacity-50" disabled={page <= 1} onclick={() => { page -= 1; load(); }}>
						Previous
					</button>
					<button type="button" class="px-3 py-1 rounded border border-border disabled:opacity-50" disabled={page * meta.itemsPerPage >= meta.total} onclick={() => { page += 1; load(); }}>
						Next
					</button>
				</div>
			</div>
		{/if}
	{/if}
</div>

{#if previewTarget}
	<PluginInstallPreviewModal
		{api}
		slug={previewTarget.slug}
		version={previewTarget.version}
		mode={previewTarget.mode}
		onClose={() => (previewTarget = null)}
		onSuccess={handleInstallSuccess}
	/>
{/if}
