<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	type DsarRequest = {
		requestUuid: string;
		siteId: number;
		requestType: string;
		intakeChannel: string;
		status: string;
		subjectUserId: number | null;
		subjectEmailHash: string | null;
		erasureStrategy: string;
		dueAt: string;
		hasExport: boolean;
		proofHash: string | null;
		createdAt: string;
	};

	type DsarItem = {
		contributorKey: string;
		pluginSlug: string;
		status: string;
		outcome: string | null;
		recordCount: number;
		affectedCount: number;
		retainedCount: number;
		legalHoldReason: string | null;
		blockingReason: string | null;
		errorMessage: string | null;
	};

	type Contributor = {
		contributorKey: string;
		pluginSlug: string;
		label: string;
		priority: number;
		categories: Array<{
			categoryKey: string;
			label: string;
			description: string;
			defaultRetentionDays: number | null;
			minRetentionDays: number;
			maxRetentionDays: number;
			defaultAction: string;
			legalBasis: string;
			supportsHardDelete: boolean;
		}>;
	};

	type RetentionPolicy = {
		siteId: number;
		contributorKey: string;
		categoryKey: string;
		enabled: boolean;
		retentionDays: number;
		action: string;
		legalBasis: string;
	};

	type RetentionRun = {
		id: number;
		siteId: number;
		triggerType: string;
		dryRun: boolean;
		status: string;
		policiesEvaluated: number;
		totalDeleted: number;
		totalAnonymized: number;
		startedAt: string;
	};

	let activeTab = $state<'queue' | 'retention' | 'inventory'>('queue');
	let loading = $state(false);
	let error = $state<string | null>(null);
	let notice = $state<string | null>(null);

	let requests = $state<DsarRequest[]>([]);
	let contributors = $state<Contributor[]>([]);
	let policies = $state<RetentionPolicy[]>([]);
	let retentionRuns = $state<RetentionRun[]>([]);
	let selectedDetail = $state<{ request: DsarRequest; items: DsarItem[]; proof: unknown } | null>(null);

	let filterStatus = $state('');
	let filterType = $state('');

	let newType = $state<'access' | 'portability' | 'erasure'>('access');
	let newEmail = $state('');
	let newUserId = $state('');
	let newStrategy = $state<'anonymize' | 'delete'>('anonymize');
	let newNote = $state('');
	let showCreateModal = $state(false);

	let rejectTargetUuid = $state<string | null>(null);
	let rejectReason = $state('');

	let policyDrafts = $state<Record<string, { days: number; action: string }>>({});

	async function loadAll(): Promise<void> {
		loading = true;
		error = null;
		try {
			const params = new URLSearchParams();
			if (filterStatus) params.set('status', filterStatus);
			if (filterType) params.set('requestType', filterType);
			const qs = params.toString() ? `?${params.toString()}` : '';

			const [reqData, contribData, polData, runsData] = await Promise.all([
				api.get(`/admin/privacy/dsar/requests${qs}`) as Promise<{ requests: DsarRequest[] }>,
				api.get('/admin/privacy/dsar/contributors') as Promise<{ contributors: Contributor[] }>,
				api.get('/admin/privacy/dsar/retention/policies') as Promise<{ policies: RetentionPolicy[] }>,
				api.get('/admin/privacy/dsar/retention/runs') as Promise<{ runs: RetentionRun[] }>,
			]);
			requests = reqData.requests ?? [];
			contributors = contribData.contributors ?? [];
			policies = polData.policies ?? [];
			retentionRuns = runsData.runs ?? [];

			const drafts: Record<string, { days: number; action: string }> = {};
			for (const c of contributors) {
				for (const cat of c.categories) {
					const k = `${c.contributorKey}|${cat.categoryKey}`;
					const existing = policies.find((p) => p.contributorKey === c.contributorKey && p.categoryKey === cat.categoryKey);
					drafts[k] = {
						days: existing?.retentionDays ?? cat.defaultRetentionDays ?? cat.minRetentionDays,
						action: existing?.action ?? cat.defaultAction,
					};
				}
			}
			policyDrafts = drafts;
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load DSAR data.';
		} finally {
			loading = false;
		}
	}

	async function openDetail(uuid: string): Promise<void> {
		error = null;
		try {
			selectedDetail = (await api.get(`/admin/privacy/dsar/requests/${encodeURIComponent(uuid)}`)) as {
				request: DsarRequest;
				items: DsarItem[];
				proof: unknown;
			};
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load request details.';
		}
	}

	async function createRequest(): Promise<void> {
		error = null;
		notice = null;
		try {
			await api.post('/admin/privacy/dsar/requests', {
				requestType: newType,
				subjectEmail: newEmail.trim() || null,
				subjectUserId: newUserId.trim() ? Number(newUserId.trim()) : null,
				erasureStrategy: newStrategy,
				note: newNote.trim() || null,
			});
			showCreateModal = false;
			newEmail = '';
			newUserId = '';
			newNote = '';
			notice = 'DSAR request created.';
			await loadAll();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to create DSAR request.';
		}
	}

	async function runAction(uuid: string, action: 'approve' | 'execute'): Promise<void> {
		error = null;
		notice = null;
		try {
			await api.post(`/admin/privacy/dsar/requests/${encodeURIComponent(uuid)}/${action}`, {});
			notice = action === 'execute' ? 'DSAR request queued for execution.' : 'DSAR request approved and queued.';
			await loadAll();
			await openDetail(uuid);
		} catch (e) {
			error = e instanceof Error ? e.message : `Failed to ${action} request.`;
		}
	}

	async function submitReject(): Promise<void> {
		if (!rejectTargetUuid || !rejectReason.trim()) return;
		error = null;
		notice = null;
		try {
			const uuid = rejectTargetUuid;
			await api.post(`/admin/privacy/dsar/requests/${encodeURIComponent(uuid)}/reject`, {
				reason: rejectReason.trim(),
			});
			rejectTargetUuid = null;
			rejectReason = '';
			notice = 'DSAR request rejected.';
			await loadAll();
			if (selectedDetail?.request.requestUuid === uuid) {
				await openDetail(uuid);
			}
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to reject request.';
		}
	}

	async function downloadZip(uuid: string): Promise<void> {
		error = null;
		try {
			const headers: Record<string, string> = {};
			if ((api as unknown as { token?: string }).token) {
				headers['X-AUTH-TOKEN'] = (api as unknown as { token: string }).token;
			}
			const baseUrl = (api as unknown as { baseUrl?: string }).baseUrl ?? '/api';
			const res = await fetch(`${baseUrl}/admin/privacy/dsar/requests/${encodeURIComponent(uuid)}/download`, {
				credentials: 'same-origin',
				headers,
			});
			if (res.status === 403) {
				const body = (await res.json().catch(() => ({}))) as { code?: string; reauthUrl?: string; detail?: string };
				if (body.code === 'reauthentication_required' && body.reauthUrl) {
					window.location.href = body.reauthUrl;
					return;
				}
				throw new Error(body.detail ?? 'Access denied.');
			}
			if (!res.ok) {
				throw new Error(`Download failed (HTTP ${res.status}).`);
			}
			const blob = await res.blob();
			const url = URL.createObjectURL(blob);
			const a = document.createElement('a');
			a.href = url;
			a.download = `dsar-export-${uuid}.zip`;
			document.body.appendChild(a);
			a.click();
			a.remove();
			URL.revokeObjectURL(url);
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to download export ZIP.';
		}
	}

	async function downloadProof(uuid: string): Promise<void> {
		error = null;
		try {
			const data = await api.get(`/admin/privacy/dsar/requests/${encodeURIComponent(uuid)}/proof`);
			const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
			const url = URL.createObjectURL(blob);
			const a = document.createElement('a');
			a.href = url;
			a.download = `dsar-proof-${uuid}.json`;
			document.body.appendChild(a);
			a.click();
			a.remove();
			URL.revokeObjectURL(url);
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to download proof JSON.';
		}
	}

	async function savePolicy(contributorKey: string, categoryKey: string, enabled: boolean): Promise<void> {
		error = null;
		notice = null;
		const draft = policyDrafts[`${contributorKey}|${categoryKey}`];
		if (!draft) return;
		try {
			await api.put('/admin/privacy/dsar/retention/policies', {
				contributorKey,
				categoryKey,
				enabled,
				retentionDays: Number(draft.days),
				action: draft.action,
			});
			notice = `Saved retention policy for ${contributorKey}/${categoryKey}.`;
			await loadAll();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to save retention policy.';
		}
	}

	async function triggerRetention(dryRun: boolean): Promise<void> {
		error = null;
		notice = null;
		try {
			const res = (await api.post('/admin/privacy/dsar/retention/run', { dryRun })) as {
				run: { policiesEvaluated: number; totalDeleted: number; totalAnonymized: number };
			};
			notice = `${dryRun ? 'Dry-run' : 'Retention run'} complete: ${res.run.policiesEvaluated} policies, ${res.run.totalDeleted} deleted, ${res.run.totalAnonymized} anonymized.`;
			await loadAll();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to run retention policies.';
		}
	}

	function findPolicy(contributorKey: string, categoryKey: string): RetentionPolicy | undefined {
		return policies.find((p) => p.contributorKey === contributorKey && p.categoryKey === categoryKey);
	}

	onMount(() => {
		void loadAll();
	});
</script>

<div class="p-6 space-y-6">
	<div class="flex items-center justify-between">
		<div>
			<h1 class="text-2xl font-semibold">Privacy DSAR &amp; Retention Policies</h1>
			<p class="text-sm text-gray-500">Orchestrate GDPR access, portability, and erasure workflows with AuditRecorder proof.</p>
		</div>
		<button
			type="button"
			class="px-4 py-2 rounded bg-blue-600 text-white text-sm font-medium hover:bg-blue-700"
			onclick={() => (showCreateModal = true)}
		>
			New DSAR Request
		</button>
	</div>

	{#if error}
		<div class="p-3 rounded bg-red-50 border border-red-200 text-red-800 text-sm">{error}</div>
	{/if}
	{#if notice}
		<div class="p-3 rounded bg-green-50 border border-green-200 text-green-800 text-sm">{notice}</div>
	{/if}

	<div class="flex gap-2 border-b">
		<button type="button" class="px-4 py-2 text-sm font-medium border-b-2 {activeTab === 'queue' ? 'border-blue-600 text-blue-600' : 'border-transparent text-gray-600'}" onclick={() => (activeTab = 'queue')}>
			DSAR Queue ({requests.length})
		</button>
		<button type="button" class="px-4 py-2 text-sm font-medium border-b-2 {activeTab === 'retention' ? 'border-blue-600 text-blue-600' : 'border-transparent text-gray-600'}" onclick={() => (activeTab = 'retention')}>
			Retention Policies
		</button>
		<button type="button" class="px-4 py-2 text-sm font-medium border-b-2 {activeTab === 'inventory' ? 'border-blue-600 text-blue-600' : 'border-transparent text-gray-600'}" onclick={() => (activeTab = 'inventory')}>
			Data Inventory ({contributors.length})
		</button>
	</div>

	{#if loading}
		<p class="text-sm text-gray-500">Loading...</p>
	{:else if activeTab === 'queue'}
		<div class="flex gap-2 items-center text-sm">
			<select class="border rounded px-2 py-1" bind:value={filterStatus} onchange={() => loadAll()}>
				<option value="">All statuses</option>
				<option value="pending_verification">Pending verification</option>
				<option value="awaiting_approval">Awaiting approval</option>
				<option value="verified">Verified</option>
				<option value="in_progress">In progress</option>
				<option value="completed">Completed</option>
				<option value="completed_with_exceptions">Completed with exceptions</option>
				<option value="failed">Failed</option>
				<option value="rejected">Rejected</option>
			</select>
			<select class="border rounded px-2 py-1" bind:value={filterType} onchange={() => loadAll()}>
				<option value="">All types</option>
				<option value="access">Access</option>
				<option value="portability">Portability</option>
				<option value="erasure">Erasure</option>
			</select>
		</div>

		<div class="overflow-x-auto border rounded">
			<table class="min-w-full divide-y text-sm">
				<thead class="bg-gray-50">
					<tr>
						<th class="px-3 py-2 text-left">UUID</th>
						<th class="px-3 py-2 text-left">Type</th>
						<th class="px-3 py-2 text-left">Channel</th>
						<th class="px-3 py-2 text-left">Status</th>
						<th class="px-3 py-2 text-left">SLA Due</th>
						<th class="px-3 py-2 text-right">Actions</th>
					</tr>
				</thead>
				<tbody class="divide-y">
					{#each requests as req}
						<tr>
							<td class="px-3 py-2 font-mono text-xs">{req.requestUuid}</td>
							<td class="px-3 py-2 uppercase text-xs font-medium">{req.requestType}</td>
							<td class="px-3 py-2 text-xs">{req.intakeChannel}</td>
							<td class="px-3 py-2 text-xs font-medium">{req.status}</td>
							<td class="px-3 py-2 text-xs">{req.dueAt.slice(0, 10)}</td>
							<td class="px-3 py-2 text-right space-x-2">
								<button type="button" class="text-blue-600 hover:underline text-xs" onclick={() => openDetail(req.requestUuid)}>Inspect</button>
								{#if req.status === 'awaiting_approval'}
									<button type="button" class="text-amber-600 hover:underline text-xs" onclick={() => runAction(req.requestUuid, 'approve')}>Approve</button>
								{:else if req.status === 'verified' || req.status === 'failed'}
									<button type="button" class="text-green-600 hover:underline text-xs" onclick={() => runAction(req.requestUuid, 'execute')}>Execute</button>
								{/if}
								{#if !['completed', 'completed_with_exceptions', 'rejected', 'cancelled'].includes(req.status)}
									<button type="button" class="text-red-600 hover:underline text-xs" onclick={() => (rejectTargetUuid = req.requestUuid)}>Reject</button>
								{/if}
								{#if req.hasExport}
									<button type="button" class="text-indigo-600 hover:underline text-xs" onclick={() => downloadZip(req.requestUuid)}>Download ZIP</button>
								{/if}
								{#if req.proofHash}
									<button type="button" class="text-gray-700 hover:underline text-xs" onclick={() => downloadProof(req.requestUuid)}>Proof JSON</button>
								{/if}
							</td>
						</tr>
					{:else}
						<tr><td colspan="6" class="px-3 py-6 text-center text-gray-500">No DSAR requests found.</td></tr>
					{/each}
				</tbody>
			</table>
		</div>

		{#if selectedDetail}
			<div class="p-4 border rounded bg-gray-50 space-y-3">
				<div class="flex justify-between items-center">
					<h2 class="font-semibold text-sm">Request {selectedDetail.request.requestUuid} ({selectedDetail.request.status})</h2>
					<button type="button" class="text-xs text-gray-500 hover:underline" onclick={() => (selectedDetail = null)}>Close</button>
				</div>
				{#if selectedDetail.request.proofHash}
					<p class="text-xs font-mono text-gray-600">Proof SHA-256: {selectedDetail.request.proofHash}</p>
				{/if}
				<table class="min-w-full text-xs border bg-white">
					<thead class="bg-gray-100">
						<tr>
							<th class="px-2 py-1 text-left">Contributor</th>
							<th class="px-2 py-1 text-left">Status</th>
							<th class="px-2 py-1 text-left">Outcome</th>
							<th class="px-2 py-1 text-right">Records</th>
							<th class="px-2 py-1 text-right">Affected</th>
							<th class="px-2 py-1 text-left">Notes</th>
						</tr>
					</thead>
					<tbody class="divide-y">
						{#each selectedDetail.items as item}
							<tr>
								<td class="px-2 py-1 font-mono">{item.contributorKey}</td>
								<td class="px-2 py-1">{item.status}</td>
								<td class="px-2 py-1">{item.outcome ?? '-'}</td>
								<td class="px-2 py-1 text-right">{item.recordCount}</td>
								<td class="px-2 py-1 text-right">{item.affectedCount}</td>
								<td class="px-2 py-1 text-gray-600">{item.blockingReason ?? item.legalHoldReason ?? item.errorMessage ?? ''}</td>
							</tr>
						{/each}
					</tbody>
				</table>
			</div>
		{/if}
	{:else if activeTab === 'retention'}
		<div class="flex gap-2">
			<button type="button" class="px-3 py-1.5 rounded border text-sm" onclick={() => triggerRetention(true)}>Dry-Run Preview</button>
			<button type="button" class="px-3 py-1.5 rounded bg-amber-600 text-white text-sm" onclick={() => triggerRetention(false)}>Run Enabled Policies Now</button>
		</div>
		<div class="space-y-3">
			{#each contributors as c}
				{#each c.categories as cat}
					{@const key = `${c.contributorKey}|${cat.categoryKey}`}
					{@const existing = findPolicy(c.contributorKey, cat.categoryKey)}
					{@const draft = policyDrafts[key]}
					<div class="p-3 border rounded flex flex-wrap items-center justify-between gap-3 text-sm">
						<div>
							<div class="font-medium">{c.label} — {cat.label}</div>
							<div class="text-xs text-gray-500">{c.contributorKey}/{cat.categoryKey} · Basis: {cat.legalBasis} · Bounds: {cat.minRetentionDays}–{cat.maxRetentionDays}d</div>
						</div>
						{#if draft}
							<div class="flex items-center gap-2">
								<input type="number" class="w-20 border rounded px-2 py-1 text-xs" min={cat.minRetentionDays} max={cat.maxRetentionDays} bind:value={draft.days} />
								<select class="border rounded px-2 py-1 text-xs" bind:value={draft.action}>
									<option value="delete">delete</option>
									<option value="anonymize">anonymize</option>
								</select>
								<button
									type="button"
									class="px-3 py-1 rounded text-xs border {existing?.enabled ? 'bg-green-50 border-green-400 text-green-800' : 'bg-gray-50 text-gray-700'}"
									onclick={() => savePolicy(c.contributorKey, cat.categoryKey, !(existing?.enabled ?? false))}
								>
									{existing?.enabled ? 'Enabled' : 'Disabled'}
								</button>
								<button type="button" class="px-2 py-1 rounded text-xs border hover:bg-gray-100" onclick={() => savePolicy(c.contributorKey, cat.categoryKey, existing?.enabled ?? false)}>
									Save
								</button>
							</div>
						{/if}
					</div>
				{/each}
			{/each}
		</div>

		{#if retentionRuns.length > 0}
			<div class="space-y-2">
				<h2 class="text-sm font-semibold">Recent Retention Runs</h2>
				<table class="min-w-full text-xs border">
					<thead class="bg-gray-50">
						<tr>
							<th class="px-2 py-1 text-left">Started</th>
							<th class="px-2 py-1 text-left">Trigger</th>
							<th class="px-2 py-1 text-left">Mode</th>
							<th class="px-2 py-1 text-left">Status</th>
							<th class="px-2 py-1 text-right">Policies</th>
							<th class="px-2 py-1 text-right">Deleted</th>
							<th class="px-2 py-1 text-right">Anonymized</th>
						</tr>
					</thead>
					<tbody class="divide-y">
						{#each retentionRuns as r}
							<tr>
								<td class="px-2 py-1">{r.startedAt.slice(0, 19).replace('T', ' ')}</td>
								<td class="px-2 py-1">{r.triggerType}</td>
								<td class="px-2 py-1">{r.dryRun ? 'dry-run' : 'live'}</td>
								<td class="px-2 py-1">{r.status}</td>
								<td class="px-2 py-1 text-right">{r.policiesEvaluated}</td>
								<td class="px-2 py-1 text-right">{r.totalDeleted}</td>
								<td class="px-2 py-1 text-right">{r.totalAnonymized}</td>
							</tr>
						{/each}
					</tbody>
				</table>
			</div>
		{/if}
	{:else}
		<div class="space-y-3">
			{#each contributors as c}
				<div class="p-4 border rounded">
					<div class="flex justify-between">
						<h3 class="font-semibold text-sm">{c.label} <span class="font-mono text-xs text-gray-500">({c.contributorKey})</span></h3>
						<span class="text-xs text-gray-500">Plugin: {c.pluginSlug} · Priority: {c.priority}</span>
					</div>
					<ul class="mt-2 space-y-1 text-xs text-gray-600">
						{#each c.categories as cat}
							<li><strong>{cat.label}</strong> ({cat.categoryKey}): {cat.description} [Legal basis: {cat.legalBasis}]</li>
						{/each}
					</ul>
				</div>
			{/each}
		</div>
	{/if}

	{#if showCreateModal}
		<div class="fixed inset-0 bg-black/40 flex items-center justify-center p-4 z-50">
			<div class="bg-white rounded-lg p-6 max-w-md w-full space-y-4">
				<h2 class="text-lg font-semibold">New DSAR Request</h2>
				<div class="space-y-3 text-sm">
					<label class="block">
						<span class="text-gray-700">Request Type</span>
						<select class="mt-1 block w-full border rounded px-2 py-1.5" bind:value={newType}>
							<option value="access">Access (Art. 15)</option>
							<option value="portability">Portability (Art. 20)</option>
							<option value="erasure">Erasure (Art. 17)</option>
						</select>
					</label>
					<label class="block">
						<span class="text-gray-700">Subject Email</span>
						<input type="email" class="mt-1 block w-full border rounded px-2 py-1.5" bind:value={newEmail} placeholder="user@example.com" />
					</label>
					<label class="block">
						<span class="text-gray-700">Subject User ID (optional)</span>
						<input type="number" class="mt-1 block w-full border rounded px-2 py-1.5" bind:value={newUserId} />
					</label>
					{#if newType === 'erasure'}
						<label class="block">
							<span class="text-gray-700">Erasure Strategy</span>
							<select class="mt-1 block w-full border rounded px-2 py-1.5" bind:value={newStrategy}>
								<option value="anonymize">Anonymize in place (recommended)</option>
								<option value="delete">Hard delete where allowed</option>
							</select>
						</label>
					{/if}
					<label class="block">
						<span class="text-gray-700">Note (optional)</span>
						<textarea class="mt-1 block w-full border rounded px-2 py-1.5" rows="2" bind:value={newNote}></textarea>
					</label>
				</div>
				<div class="flex justify-end gap-2">
					<button type="button" class="px-3 py-1.5 rounded border text-sm" onclick={() => (showCreateModal = false)}>Cancel</button>
					<button type="button" class="px-3 py-1.5 rounded bg-blue-600 text-white text-sm" onclick={createRequest}>Create</button>
				</div>
			</div>
		</div>
	{/if}

	{#if rejectTargetUuid}
		<div class="fixed inset-0 bg-black/40 flex items-center justify-center p-4 z-50">
			<div class="bg-white rounded-lg p-6 max-w-md w-full space-y-4">
				<h2 class="text-lg font-semibold">Reject DSAR Request</h2>
				<textarea class="block w-full border rounded px-2 py-1.5 text-sm" rows="3" bind:value={rejectReason} placeholder="Enter rejection reason..."></textarea>
				<div class="flex justify-end gap-2">
					<button type="button" class="px-3 py-1.5 rounded border text-sm" onclick={() => (rejectTargetUuid = null)}>Cancel</button>
					<button type="button" class="px-3 py-1.5 rounded bg-red-600 text-white text-sm" onclick={submitReject}>Reject</button>
				</div>
			</div>
		</div>
	{/if}
</div>
