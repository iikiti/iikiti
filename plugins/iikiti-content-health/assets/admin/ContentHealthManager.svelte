<script lang="ts">
	import { onMount } from 'svelte';

	let activeTab = $state<'broken-links' | 'staleness' | 'not-found' | 'settings'>('broken-links');
	let summary = $state<Record<string, any> | null>(null);
	let brokenLinks = $state<Array<Record<string, any>>>([]);
	let policies = $state<Array<Record<string, any>>>([]);
	let stalenessItems = $state<Array<Record<string, any>>>([]);
	let notFoundItems = $state<Array<Record<string, any>>>([]);
	let busy = $state(false);
	let statusMessage = $state('');

	let newPolicyName = $state('');
	let newPolicyType = $state('page');
	let newPolicyPrefix = $state('');
	let newPolicyCadence = $state(90);

	async function apiFetch(path: string, init: RequestInit = {}) {
		const res = await fetch(`/api/admin/content-health${path}`, {
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', ...(init.headers ?? {}) },
			...init,
		});
		return res.json();
	}

	async function loadAll() {
		busy = true;
		try {
			const [sum, bl, pol, st, nf] = await Promise.all([
				apiFetch('/summary'),
				apiFetch('/broken-links'),
				apiFetch('/policies'),
				apiFetch('/staleness'),
				apiFetch('/not-found'),
			]);
			summary = sum;
			brokenLinks = bl.items ?? [];
			policies = pol.items ?? [];
			stalenessItems = st.items ?? [];
			notFoundItems = nf.items ?? [];
		} finally {
			busy = false;
		}
	}

	async function triggerScan() {
		busy = true;
		statusMessage = 'Running broken-link scan...';
		try {
			await apiFetch('/scans', { method: 'POST' });
			await loadAll();
			statusMessage = 'Link scan completed.';
		} finally {
			busy = false;
		}
	}

	async function createPolicy() {
		if (!newPolicyName.trim()) return;
		await apiFetch('/policies', {
			method: 'POST',
			body: JSON.stringify({
				name: newPolicyName.trim(),
				contentType: newPolicyType,
				pathPrefix: newPolicyPrefix.trim() || null,
				cadenceDays: Number(newPolicyCadence) || 90,
			}),
		});
		newPolicyName = '';
		newPolicyPrefix = '';
		await loadAll();
	}

	async function deletePolicy(id: number) {
		await apiFetch(`/policies/${id}`, { method: 'DELETE' });
		await loadAll();
	}

	async function evaluateStaleness() {
		busy = true;
		try {
			const res = await apiFetch('/staleness/evaluate', { method: 'POST', body: JSON.stringify({ dryRun: false }) });
			statusMessage = `Evaluated ${res.evaluated ?? 0} live items (${res.tasksCreated ?? 0} review tasks created).`;
			await loadAll();
		} finally {
			busy = false;
		}
	}

	async function triageBrokenLink(id: number, action: 'ignore' | 'reopen') {
		await apiFetch(`/broken-links/${id}/${action}`, { method: 'POST' });
		await loadAll();
	}

	async function triageNotFound(id: number, action: 'ignore' | 'resolve' | 'reopen') {
		await apiFetch(`/not-found/${id}/${action}`, { method: 'POST' });
		await loadAll();
	}

	onMount(() => { void loadAll(); });
</script>

<div class="p-6 space-y-6">
	<div class="flex items-center justify-between">
		<div>
			<h1 class="text-2xl font-semibold">Content health</h1>
			<p class="text-sm opacity-75">Pre-publish WCAG 2.2 AA governance, broken-link scanning, review cadences, and passive same-domain 404 tracking.</p>
		</div>
		<button type="button" class="px-3 py-1.5 rounded bg-blue-600 text-white text-sm" disabled={busy} onclick={triggerScan}>
			Scan links now
		</button>
	</div>

	{#if statusMessage}
		<p class="text-sm px-3 py-2 rounded border">{statusMessage}</p>
	{/if}

	<div class="flex gap-2 border-b pb-2">
		<button type="button" class="px-3 py-1.5 text-sm rounded {activeTab === 'broken-links' ? 'font-semibold underline' : ''}" onclick={() => activeTab = 'broken-links'}>
			Broken Links ({summary?.openBrokenLinks ?? 0})
		</button>
		<button type="button" class="px-3 py-1.5 text-sm rounded {activeTab === 'staleness' ? 'font-semibold underline' : ''}" onclick={() => activeTab = 'staleness'}>
			Review Cadence &amp; Staleness ({policies.length})
		</button>
		<button type="button" class="px-3 py-1.5 text-sm rounded {activeTab === 'not-found' ? 'font-semibold underline' : ''}" onclick={() => activeTab = 'not-found'}>
			Visitor 404s · Low Priority ({summary?.openNotFoundCount ?? 0})
		</button>
		<button type="button" class="px-3 py-1.5 text-sm rounded {activeTab === 'settings' ? 'font-semibold underline' : ''}" onclick={() => activeTab = 'settings'}>
			WCAG &amp; Settings
		</button>
	</div>

	{#if activeTab === 'broken-links'}
		<div class="space-y-3">
			{#if brokenLinks.length === 0}
				<p class="text-sm opacity-75">No open broken links detected.</p>
			{:else}
				<table class="w-full text-sm border-collapse">
					<thead>
						<tr class="border-b text-left">
							<th class="py-2">Source</th>
							<th class="py-2">Target URL</th>
							<th class="py-2">Scope</th>
							<th class="py-2">Reason</th>
							<th class="py-2">Actions</th>
						</tr>
					</thead>
					<tbody>
						{#each brokenLinks as link}
							<tr class="border-b">
								<td class="py-2">{link.sourceTitle || `${link.sourceType} #${link.sourceId}`}</td>
								<td class="py-2 font-mono text-xs break-all">{link.targetUrl}</td>
								<td class="py-2">{link.linkScope}</td>
								<td class="py-2">{link.failureReason}{link.httpStatus ? ` (${link.httpStatus})` : ''}</td>
								<td class="py-2">
									<button type="button" class="text-xs underline" onclick={() => triageBrokenLink(link.id, link.status === 'ignored' ? 'reopen' : 'ignore')}>
										{link.status === 'ignored' ? 'Reopen' : 'Ignore'}
									</button>
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			{/if}
		</div>
	{:else if activeTab === 'staleness'}
		<div class="space-y-4">
			<div class="flex gap-2 items-end flex-wrap">
				<label class="text-xs flex flex-col gap-1">Policy name<input class="border rounded px-2 py-1 text-sm" bind:value={newPolicyName} placeholder="HR Intranet Policies" /></label>
				<label class="text-xs flex flex-col gap-1">Content type<input class="border rounded px-2 py-1 text-sm" bind:value={newPolicyType} /></label>
				<label class="text-xs flex flex-col gap-1">Path prefix<input class="border rounded px-2 py-1 text-sm" bind:value={newPolicyPrefix} placeholder="/policies/" /></label>
				<label class="text-xs flex flex-col gap-1">Cadence (days)<input type="number" class="border rounded px-2 py-1 text-sm w-24" bind:value={newPolicyCadence} /></label>
				<button type="button" class="px-3 py-1.5 rounded bg-blue-600 text-white text-sm" onclick={createPolicy}>Add policy</button>
				<button type="button" class="px-3 py-1.5 rounded border text-sm" onclick={evaluateStaleness}>Evaluate now</button>
			</div>

			{#if policies.length > 0}
				<ul class="space-y-1 text-sm">
					{#each policies as p}
						<li class="flex items-center justify-between border rounded px-3 py-2">
							<span><strong>{p.name}</strong> — {p.contentType}{p.pathPrefix ? ` (${p.pathPrefix})` : ''} · every {p.cadenceDays} days</span>
							<button type="button" class="text-xs underline text-red-600" onclick={() => deletePolicy(p.id)}>Delete</button>
						</li>
					{/each}
				</ul>
			{/if}

			{#if stalenessItems.length > 0}
				<p class="text-xs opacity-75">Overdue review items automatically appear in <a href="/workflows/tasks" class="underline">Workflow Task Inbox</a>.</p>
			{/if}
		</div>
	{:else if activeTab === 'not-found'}
		<div class="space-y-3">
			<p class="text-xs opacity-75">Passive, low-priority log of 404 hits whose same-domain referrer resolved to a valid non-404 page. Protected by per-IP rate limits and a site surge circuit breaker.</p>
			{#if notFoundItems.length === 0}
				<p class="text-sm opacity-75">No open same-domain referrer 404 issues.</p>
			{:else}
				<table class="w-full text-sm border-collapse">
					<thead>
						<tr class="border-b text-left">
							<th class="py-2">Referring page</th>
							<th class="py-2">Missing path (404)</th>
							<th class="py-2">Hits</th>
							<th class="py-2">Actions</th>
						</tr>
					</thead>
					<tbody>
						{#each notFoundItems as item}
							<tr class="border-b">
								<td class="py-2 font-mono text-xs">{item.referrerPath}</td>
								<td class="py-2 font-mono text-xs">{item.path}</td>
								<td class="py-2">{item.hitCount}</td>
								<td class="py-2 space-x-2">
									<button type="button" class="text-xs underline" onclick={() => triageNotFound(item.id, 'resolve')}>Resolve</button>
									<button type="button" class="text-xs underline" onclick={() => triageNotFound(item.id, 'ignore')}>Ignore</button>
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			{/if}
		</div>
	{:else}
		<div class="space-y-2 text-sm">
			<p><strong>WCAG 2.2 AA Mode:</strong> {summary?.settings?.wcag_mode ?? 'advisory'}</p>
			<p><strong>Scheduled Link Scanner:</strong> {summary?.settings?.link_scanner_enabled ? 'Enabled' : 'Disabled'} (every {summary?.settings?.scan_interval_hours ?? 24}h)</p>
			<p><strong>Default Review Cadence:</strong> {summary?.settings?.default_review_cadence_days ?? 0} days</p>
			<p><strong>Same-Domain 404 Monitor:</strong> {summary?.settings?.not_found_monitor_enabled ? 'Enabled' : 'Disabled'}</p>
			<p class="text-xs opacity-75">Configure all options under Site Settings → Content Health.</p>
		</div>
	{/if}
</div>
