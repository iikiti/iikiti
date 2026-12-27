<script lang="ts">
	import { onMount } from 'svelte';
	import ConsentDriftTab from './ConsentDriftTab.svelte';
	import BrandComplianceTab from './BrandComplianceTab.svelte';

	type ApiClientLike = {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: any) => Promise<any>;
		put: (path: string, body?: any) => Promise<any>;
		delete: (path: string) => Promise<any>;
	};

	let { api }: { api: ApiClientLike } = $props();

	const TABS = ['broken-links', 'staleness', 'not-found', 'consent-drift', 'brand-compliance', 'settings'] as const;
	type TabId = (typeof TABS)[number];

	let activeTab = $state<TabId>('broken-links');
	let summary = $state<Record<string, any> | null>(null);
	let brokenLinks = $state<Array<Record<string, any>>>([]);
	let policies = $state<Array<Record<string, any>>>([]);
	let stalenessItems = $state<Array<Record<string, any>>>([]);
	let notFoundItems = $state<Array<Record<string, any>>>([]);
	let busy = $state(false);
	let loaded = $state(false);
	let statusMessage = $state('');
	let error = $state('');
	let confirmDeletePolicyId = $state<number | null>(null);

	let newPolicyName = $state('');
	let newPolicyType = $state('page');
	let newPolicyPrefix = $state('');
	let newPolicyCadence = $state(90);

	async function loadAll() {
		busy = true;
		error = '';
		try {
			const [sum, bl, pol, st, nf] = await Promise.all([
				api.get('/api/admin/content-health/summary'),
				api.get('/api/admin/content-health/broken-links'),
				api.get('/api/admin/content-health/policies'),
				api.get('/api/admin/content-health/staleness'),
				api.get('/api/admin/content-health/not-found'),
			]);
			summary = sum;
			brokenLinks = bl?.items ?? [];
			policies = pol?.items ?? [];
			stalenessItems = st?.items ?? [];
			notFoundItems = nf?.items ?? [];
		} catch (e: any) {
			error = e?.message || 'Failed to load Content Health data.';
		} finally {
			busy = false;
			loaded = true;
		}
	}

	async function triggerScan() {
		busy = true;
		error = '';
		statusMessage = 'Running broken-link scan…';
		try {
			await api.post('/api/admin/content-health/scans', {});
			await loadAll();
			statusMessage = 'Link scan completed.';
		} catch (e: any) {
			error = e?.message || 'Link scan failed.';
			statusMessage = '';
		} finally {
			busy = false;
		}
	}

	async function createPolicy(e: SubmitEvent) {
		e.preventDefault();
		if (!newPolicyName.trim()) return;
		busy = true;
		error = '';
		try {
			await api.post('/api/admin/content-health/policies', {
				name: newPolicyName.trim(),
				contentType: newPolicyType,
				pathPrefix: newPolicyPrefix.trim() || null,
				cadenceDays: Number(newPolicyCadence) || 90,
			});
			newPolicyName = '';
			newPolicyPrefix = '';
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to create policy.';
		} finally {
			busy = false;
		}
	}

	async function deletePolicy(id: number) {
		busy = true;
		error = '';
		try {
			await api.delete(`/api/admin/content-health/policies/${id}`);
			confirmDeletePolicyId = null;
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to delete policy.';
		} finally {
			busy = false;
		}
	}

	async function evaluateStaleness() {
		busy = true;
		error = '';
		try {
			const res = await api.post('/api/admin/content-health/staleness/evaluate', { dryRun: false });
			statusMessage = `Evaluated ${res?.evaluated ?? 0} live items (${res?.tasksCreated ?? 0} review tasks created).`;
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Staleness evaluation failed.';
		} finally {
			busy = false;
		}
	}

	async function triageBrokenLink(id: number, action: 'ignore' | 'reopen') {
		busy = true;
		error = '';
		try {
			await api.post(`/api/admin/content-health/broken-links/${id}/${action}`, {});
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to update broken link.';
		} finally {
			busy = false;
		}
	}

	async function triageNotFound(id: number, action: 'ignore' | 'resolve' | 'reopen') {
		busy = true;
		error = '';
		try {
			await api.post(`/api/admin/content-health/not-found/${id}/${action}`, {});
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to update 404 issue.';
		} finally {
			busy = false;
		}
	}

	function handleTabKeydown(e: KeyboardEvent, idx: number) {
		let next: TabId | null = null;
		if (e.key === 'ArrowRight') {
			next = TABS[(idx + 1) % TABS.length];
		} else if (e.key === 'ArrowLeft') {
			next = TABS[(idx - 1 + TABS.length) % TABS.length];
		} else if (e.key === 'Home') {
			next = TABS[0];
		} else if (e.key === 'End') {
			next = TABS[TABS.length - 1];
		}
		if (next) {
			e.preventDefault();
			activeTab = next;
			document.getElementById(`ch-tab-${next}`)?.focus();
		}
	}

	onMount(() => { void loadAll(); });
</script>

<div class="p-6 space-y-6" aria-busy={busy}>
	<div class="flex flex-wrap items-center justify-between gap-4">
		<div>
			<h1 class="text-2xl font-semibold">Content health</h1>
			<p class="text-sm opacity-75">Pre-publish WCAG 2.2 AA &amp; brand/regulatory compliance governance, broken-link scanning, review cadences, passive 404 tracking, and consent drift scanning.</p>
		</div>
		<button type="button" class="admin-btn admin-btn-primary" disabled={busy} onclick={triggerScan}>
			Scan links now
		</button>
	</div>

	{#if error}
		<div role="alert" class="text-sm px-3 py-2 rounded border border-danger text-danger">{error}</div>
	{/if}
	{#if statusMessage}
		<p role="status" aria-live="polite" class="text-sm px-3 py-2 rounded border">{statusMessage}</p>
	{/if}

	<div class="flex flex-wrap gap-2 border-b pb-2" role="tablist" aria-label="Content health sections">
		<button id="ch-tab-broken-links" role="tab" type="button" aria-selected={activeTab === 'broken-links'} aria-controls="ch-panel-broken-links" tabindex={activeTab === 'broken-links' ? 0 : -1} class="admin-tab {activeTab === 'broken-links' ? 'active' : ''}" onclick={() => activeTab = 'broken-links'} onkeydown={(e) => handleTabKeydown(e, 0)}>
			Broken Links ({summary?.openBrokenLinks ?? 0})
		</button>
		<button id="ch-tab-staleness" role="tab" type="button" aria-selected={activeTab === 'staleness'} aria-controls="ch-panel-staleness" tabindex={activeTab === 'staleness' ? 0 : -1} class="admin-tab {activeTab === 'staleness' ? 'active' : ''}" onclick={() => activeTab = 'staleness'} onkeydown={(e) => handleTabKeydown(e, 1)}>
			Review Cadence &amp; Staleness ({policies.length})
		</button>
		<button id="ch-tab-not-found" role="tab" type="button" aria-selected={activeTab === 'not-found'} aria-controls="ch-panel-not-found" tabindex={activeTab === 'not-found' ? 0 : -1} class="admin-tab {activeTab === 'not-found' ? 'active' : ''}" onclick={() => activeTab = 'not-found'} onkeydown={(e) => handleTabKeydown(e, 2)}>
			Visitor 404s · Low Priority ({summary?.openNotFoundCount ?? 0})
		</button>
		<button id="ch-tab-consent-drift" role="tab" type="button" aria-selected={activeTab === 'consent-drift'} aria-controls="ch-panel-consent-drift" tabindex={activeTab === 'consent-drift' ? 0 : -1} class="admin-tab {activeTab === 'consent-drift' ? 'active' : ''}" onclick={() => activeTab = 'consent-drift'} onkeydown={(e) => handleTabKeydown(e, 3)}>
			Consent &amp; Script Drift ({summary?.openConsentDrift ?? 0})
		</button>
		<button id="ch-tab-brand-compliance" role="tab" type="button" aria-selected={activeTab === 'brand-compliance'} aria-controls="ch-panel-brand-compliance" tabindex={activeTab === 'brand-compliance' ? 0 : -1} class="admin-tab {activeTab === 'brand-compliance' ? 'active' : ''}" onclick={() => activeTab = 'brand-compliance'} onkeydown={(e) => handleTabKeydown(e, 4)}>
			Brand &amp; Compliance
		</button>
		<button id="ch-tab-settings" role="tab" type="button" aria-selected={activeTab === 'settings'} aria-controls="ch-panel-settings" tabindex={activeTab === 'settings' ? 0 : -1} class="admin-tab {activeTab === 'settings' ? 'active' : ''}" onclick={() => activeTab = 'settings'} onkeydown={(e) => handleTabKeydown(e, 5)}>
			WCAG &amp; Settings
		</button>
	</div>

	{#if activeTab === 'broken-links'}
		<div id="ch-panel-broken-links" role="tabpanel" aria-labelledby="ch-tab-broken-links" class="space-y-3">
			{#if !loaded && busy}
				<p class="text-sm opacity-75" role="status">Loading broken links…</p>
			{:else if brokenLinks.length === 0}
				<p class="text-sm opacity-75">No open broken links detected.</p>
			{:else}
				<div class="overflow-x-auto">
					<table class="admin-table w-full text-sm">
						<thead>
							<tr>
								<th>Source</th>
								<th>Target URL</th>
								<th>Scope</th>
								<th>Reason</th>
								<th>Actions</th>
							</tr>
						</thead>
						<tbody>
							{#each brokenLinks as link (link.id)}
								<tr>
									<td>{link.sourceTitle || `${link.sourceType} #${link.sourceId}`}</td>
									<td class="font-mono text-xs break-all">{link.targetUrl}</td>
									<td>{link.linkScope}</td>
									<td>{link.failureReason}{link.httpStatus ? ` (${link.httpStatus})` : ''}</td>
									<td>
										<button type="button" class="text-xs underline" disabled={busy} aria-label={`${link.status === 'ignored' ? 'Reopen' : 'Ignore'} link ${link.targetUrl}`} onclick={() => triageBrokenLink(link.id, link.status === 'ignored' ? 'reopen' : 'ignore')}>
											{link.status === 'ignored' ? 'Reopen' : 'Ignore'}
										</button>
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}
		</div>
	{:else if activeTab === 'staleness'}
		<div id="ch-panel-staleness" role="tabpanel" aria-labelledby="ch-tab-staleness" class="space-y-4">
			<div class="flex flex-wrap justify-between items-center gap-2">
				<h2 class="text-lg font-medium">Review Cadence Policies</h2>
				<button type="button" class="admin-btn" disabled={busy} onclick={evaluateStaleness}>Evaluate staleness now</button>
			</div>
			<form class="flex flex-wrap items-end gap-2" onsubmit={createPolicy}>
				<div>
					<label for="policy-name" class="block text-xs mb-1">Policy name</label>
					<input id="policy-name" class="admin-input" placeholder="Policy name" required bind:value={newPolicyName} />
				</div>
				<div>
					<label for="policy-type" class="block text-xs mb-1">Content type</label>
					<input id="policy-type" class="admin-input w-28" placeholder="page" bind:value={newPolicyType} />
				</div>
				<div>
					<label for="policy-prefix" class="block text-xs mb-1">Path prefix</label>
					<input id="policy-prefix" class="admin-input w-36" placeholder="/docs" bind:value={newPolicyPrefix} />
				</div>
				<div>
					<label for="policy-cadence" class="block text-xs mb-1">Days</label>
					<input id="policy-cadence" type="number" class="admin-input w-20" bind:value={newPolicyCadence} />
				</div>
				<button type="submit" class="admin-btn admin-btn-primary" disabled={busy}>Add policy</button>
			</form>
			{#if policies.length === 0}
				<p class="text-sm opacity-75">No review policies configured yet.</p>
			{:else}
				<ul class="divide-y text-sm">
					{#each policies as p (p.id)}
						<li class="py-2 flex items-center justify-between gap-2">
							<span><strong>{p.name}</strong> — {p.contentType || 'any'} {p.pathPrefix ? `(${p.pathPrefix})` : ''} · every {p.cadenceDays} days</span>
							{#if confirmDeletePolicyId === p.id}
								<span class="space-x-2">
									<button type="button" class="text-xs underline text-danger" disabled={busy} aria-label={`Confirm delete policy ${p.name}`} onclick={() => deletePolicy(p.id)}>Confirm delete</button>
									<button type="button" class="text-xs underline" onclick={() => confirmDeletePolicyId = null}>Cancel</button>
								</span>
							{:else}
								<button type="button" class="text-xs underline text-danger" aria-label={`Delete policy ${p.name}`} onclick={() => confirmDeletePolicyId = p.id}>Delete</button>
							{/if}
						</li>
					{/each}
				</ul>
			{/if}
			<p class="text-xs opacity-75">Due reviews: {stalenessItems.length}. Active review tasks appear in the <a href="#/workflows/tasks" class="underline">Workflow Task Inbox</a>.</p>
		</div>
	{:else if activeTab === 'not-found'}
		<div id="ch-panel-not-found" role="tabpanel" aria-labelledby="ch-tab-not-found" class="space-y-3">
			{#if !loaded && busy}
				<p class="text-sm opacity-75" role="status">Loading 404 issues…</p>
			{:else if notFoundItems.length === 0}
				<p class="text-sm opacity-75">No open same-domain referrer 404 issues recorded.</p>
			{:else}
				<div class="overflow-x-auto">
					<table class="admin-table w-full text-sm">
						<thead>
							<tr>
								<th>Referrer</th>
								<th>Broken Path</th>
								<th>Hits</th>
								<th>Actions</th>
							</tr>
						</thead>
						<tbody>
							{#each notFoundItems as item (item.id)}
								<tr>
									<td class="font-mono text-xs">{item.referrerPath}</td>
									<td class="font-mono text-xs">{item.path}</td>
									<td>{item.hitCount}</td>
									<td class="space-x-2">
										<button type="button" class="text-xs underline" disabled={busy} aria-label={`Resolve 404 ${item.path}`} onclick={() => triageNotFound(item.id, 'resolve')}>Resolve</button>
										<button type="button" class="text-xs underline" disabled={busy} aria-label={`Ignore 404 ${item.path}`} onclick={() => triageNotFound(item.id, 'ignore')}>Ignore</button>
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}
		</div>
	{:else if activeTab === 'consent-drift'}
		<div id="ch-panel-consent-drift" role="tabpanel" aria-labelledby="ch-tab-consent-drift">
			<ConsentDriftTab {api} />
		</div>
	{:else if activeTab === 'brand-compliance'}
		<div id="ch-panel-brand-compliance" role="tabpanel" aria-labelledby="ch-tab-brand-compliance">
			<BrandComplianceTab {api} />
		</div>
	{:else}
		<div id="ch-panel-settings" role="tabpanel" aria-labelledby="ch-tab-settings" class="space-y-2 text-sm">
			<p><strong>WCAG 2.2 AA Mode:</strong> {summary?.settings?.wcag_mode ?? 'advisory'}</p>
			<p><strong>Brand Voice &amp; Regulatory Linter:</strong> {summary?.settings?.brand_lint_mode ?? 'advisory'}</p>
			<p><strong>Scheduled Link Scanner:</strong> {summary?.settings?.link_scanner_enabled ? 'Enabled' : 'Disabled'} (every {summary?.settings?.scan_interval_hours ?? 24}h)</p>
			<p><strong>Default Review Cadence:</strong> {summary?.settings?.default_review_cadence_days ?? 0} days</p>
			<p><strong>Same-Domain 404 Monitor:</strong> {summary?.settings?.not_found_monitor_enabled ? 'Enabled' : 'Disabled'}</p>
			<p><strong>Consent Drift Scanner:</strong> {summary?.settings?.drift_enabled ? 'Enabled' : 'Disabled'}</p>
			<p class="text-xs opacity-75">Configure all options under Site Settings → Content Health.</p>
		</div>
	{/if}
</div>
