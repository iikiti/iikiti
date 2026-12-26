<script lang="ts">
	import { onMount } from 'svelte';

	type ApiClientLike = {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: any) => Promise<any>;
		delete: (path: string) => Promise<any>;
	};

	let { api }: { api: ApiClientLike } = $props();

	let issues = $state<Array<Record<string, any>>>([]);
	let scans = $state<Array<Record<string, any>>>([]);
	let allowlist = $state<Array<Record<string, any>>>([]);
	let statusFilter = $state('open');
	let busy = $state(false);
	let loaded = $state(false);
	let message = $state('');
	let error = $state('');
	let confirmDeleteAllowlistId = $state<number | null>(null);

	let newEntryType = $state<'cookie' | 'storage_key' | 'origin'>('origin');
	let newPattern = $state('');
	let newReason = $state('');

	async function loadAll() {
		busy = true;
		error = '';
		try {
			const [iss, sc, al] = await Promise.all([
				api.get(`/api/admin/content-health/consent-drift/issues?status=${encodeURIComponent(statusFilter)}`),
				api.get('/api/admin/content-health/consent-drift/scans'),
				api.get('/api/admin/content-health/consent-drift/allowlist'),
			]);
			issues = iss?.items ?? [];
			scans = sc?.items ?? [];
			allowlist = al?.items ?? [];
		} catch (e: any) {
			error = e?.message || 'Failed to load consent drift data.';
		} finally {
			busy = false;
			loaded = true;
		}
	}

	async function triggerScan() {
		busy = true;
		error = '';
		message = '';
		try {
			await api.post('/api/admin/content-health/consent-drift/scans', {});
			message = 'Consent drift scan queued in background worker.';
			await loadAll();
		} catch (e: any) {
			error = e?.message || 'Failed to queue consent drift scan.';
		} finally {
			busy = false;
		}
	}

	async function triageIssue(id: number, action: 'acknowledge' | 'resolve' | 'false-positive' | 'reopen') {
		busy = true;
		error = '';
		try {
			await api.post(`/api/admin/content-health/consent-drift/issues/${id}/${action}`, {});
			await loadAll();
		} catch (e: any) {
			error = e?.message || 'Failed to update issue status.';
		} finally {
			busy = false;
		}
	}

	async function addAllowlistEntry(e: SubmitEvent) {
		e.preventDefault();
		if (!newPattern.trim() || !newReason.trim()) return;
		busy = true;
		error = '';
		message = '';
		try {
			await api.post('/api/admin/content-health/consent-drift/allowlist', {
				entryType: newEntryType,
				pattern: newPattern.trim(),
				reason: newReason.trim(),
			});
			newPattern = '';
			newReason = '';
			message = 'Allowlist rule added.';
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to add allowlist rule.';
		} finally {
			busy = false;
		}
	}

	async function deleteAllowlistEntry(id: number) {
		busy = true;
		error = '';
		try {
			await api.delete(`/api/admin/content-health/consent-drift/allowlist/${id}`);
			confirmDeleteAllowlistId = null;
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to remove allowlist rule.';
		} finally {
			busy = false;
		}
	}

	function severityBadgeClass(sev: string): string {
		if (sev === 'critical') return 'admin-badge admin-badge-danger';
		if (sev === 'high') return 'admin-badge admin-badge-warning';
		return 'admin-badge';
	}

	onMount(() => { void loadAll(); });
</script>

<div class="space-y-6" aria-busy={busy}>
	<div class="flex flex-wrap items-center justify-between gap-4">
		<div>
			<h2 class="text-lg font-semibold">Consent &amp; Third-Party Script Drift</h2>
			<p class="text-xs opacity-75">Correlates live rendered pages, inline JS AST, Set-Cookie headers, CSP violations, and optional headless Playwright probes.</p>
		</div>
		<div class="flex flex-wrap items-center gap-2">
			<label for="drift-status-filter" class="sr-only">Filter issues by status</label>
			<select id="drift-status-filter" class="admin-input" bind:value={statusFilter} onchange={loadAll}>
				<option value="open">Open</option>
				<option value="acknowledged">Acknowledged</option>
				<option value="resolved">Resolved</option>
				<option value="false_positive">False positive</option>
				<option value="all">All</option>
			</select>
			<button type="button" class="admin-btn admin-btn-primary" disabled={busy} onclick={triggerScan}>
				Run drift scan
			</button>
		</div>
	</div>

	{#if error}
		<div role="alert" class="text-sm px-3 py-2 rounded border border-danger text-danger">{error}</div>
	{/if}
	{#if message}
		<div role="status" aria-live="polite" class="text-sm px-3 py-2 rounded border">{message}</div>
	{/if}

	<div class="space-y-2">
		<h3 class="text-sm font-semibold">Drift Remediation Queue ({issues.length})</h3>
		{#if !loaded && busy}
			<p class="text-sm opacity-75" role="status">Loading consent drift issues…</p>
		{:else if issues.length === 0}
			<p class="text-sm opacity-75">No consent or script drift issues match the selected filter.</p>
		{:else}
			<div class="overflow-x-auto">
				<table class="admin-table w-full text-sm">
					<thead>
						<tr>
							<th>Severity</th>
							<th>Type</th>
							<th>Identifier / Origin</th>
							<th>Signals</th>
							<th>CSP Hits</th>
							<th>Vendor / Hint</th>
							<th>Actions</th>
						</tr>
					</thead>
					<tbody>
						{#each issues as issue (issue.id)}
							<tr>
								<td><span class={severityBadgeClass(issue.severity)}>{issue.severity}</span></td>
								<td class="text-xs">{issue.findingType}</td>
								<td class="font-mono text-xs break-all">{issue.identifier}</td>
								<td class="text-xs">{(issue.sourceSignals ?? []).join(', ')}</td>
								<td class="text-xs">{issue.cspViolationCount ?? 0}</td>
								<td class="text-xs max-w-xs">
									{#if issue.matchedKnownVendor}
										<div class="font-semibold">{issue.matchedKnownVendor}</div>
									{/if}
									<div class="opacity-75">{issue.remediationHint}</div>
								</td>
								<td class="text-xs space-x-2 whitespace-nowrap">
									{#if issue.status === 'open'}
										<button type="button" class="underline" disabled={busy} aria-label={`Acknowledge ${issue.identifier}`} onclick={() => triageIssue(issue.id, 'acknowledge')}>Acknowledge</button>
										<button type="button" class="underline" disabled={busy} aria-label={`Resolve ${issue.identifier}`} onclick={() => triageIssue(issue.id, 'resolve')}>Resolve</button>
										<button type="button" class="underline" disabled={busy} aria-label={`Mark ${issue.identifier} as false positive`} onclick={() => triageIssue(issue.id, 'false-positive')}>False positive</button>
									{:else}
										<button type="button" class="underline" disabled={busy} aria-label={`Reopen ${issue.identifier}`} onclick={() => triageIssue(issue.id, 'reopen')}>Reopen</button>
									{/if}
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			</div>
		{/if}
	</div>

	<div class="space-y-3 border-t pt-4">
		<h3 class="text-sm font-semibold">Approved Allowlist ({allowlist.length})</h3>
		<form class="flex flex-wrap items-end gap-2" onsubmit={addAllowlistEntry}>
			<div>
				<label for="allowlist-type" class="block text-xs mb-1">Type</label>
				<select id="allowlist-type" class="admin-input" bind:value={newEntryType}>
					<option value="origin">Origin</option>
					<option value="cookie">Cookie</option>
					<option value="storage_key">Storage Key</option>
				</select>
			</div>
			<div>
				<label for="allowlist-pattern" class="block text-xs mb-1">Pattern</label>
				<input id="allowlist-pattern" type="text" class="admin-input" placeholder="e.g. cdn.example.com" required bind:value={newPattern} />
			</div>
			<div class="flex-1 min-w-48">
				<label for="allowlist-reason" class="block text-xs mb-1">Justification</label>
				<input id="allowlist-reason" type="text" class="admin-input w-full" placeholder="Reason for exception" required bind:value={newReason} />
			</div>
			<button type="submit" class="admin-btn" disabled={busy}>Add</button>
		</form>
		{#if allowlist.length > 0}
			<ul class="divide-y text-sm">
				{#each allowlist as item (item.id)}
					<li class="py-2 flex flex-wrap items-center justify-between gap-2">
						<div>
							<span class="admin-badge mr-2">{item.entryType}</span>
							<span class="font-mono text-xs">{item.pattern}</span>
							<span class="opacity-75 ml-2">— {item.reason}</span>
						</div>
						{#if confirmDeleteAllowlistId === item.id}
							<span class="space-x-2">
								<button type="button" class="text-xs underline text-danger" disabled={busy} aria-label={`Confirm remove ${item.pattern}`} onclick={() => deleteAllowlistEntry(item.id)}>Confirm remove</button>
								<button type="button" class="text-xs underline" onclick={() => confirmDeleteAllowlistId = null}>Cancel</button>
							</span>
						{:else}
							<button type="button" class="text-xs underline text-danger" aria-label={`Remove allowlist rule ${item.pattern}`} onclick={() => confirmDeleteAllowlistId = item.id}>Remove</button>
						{/if}
					</li>
				{/each}
			</ul>
		{/if}
	</div>

	{#if scans.length > 0}
		<div class="space-y-2 border-t pt-4">
			<h3 class="text-sm font-semibold">Recent Scans</h3>
			<ul class="text-xs space-y-1 opacity-80">
				{#each scans.slice(0, 5) as scan (scan.id)}
					<li>
						#{scan.id} [{scan.status}] ({scan.triggerType}) — {scan.pagesScanned} pages, {scan.cspReportsCorrelated} CSP hits, headless={scan.headlessUsed ? 'yes' : 'no'}, +{scan.findingsOpened} / -{scan.findingsResolved}
					</li>
				{/each}
			</ul>
		</div>
	{/if}
</div>
