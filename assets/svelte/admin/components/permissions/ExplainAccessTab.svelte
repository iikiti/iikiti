<script lang="ts">
	import { onDestroy } from 'svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';

	interface Props {
		api: any;
		sites?: any[];
		users?: any[];
		isGlobalAdmin?: boolean;
		defaultSiteId?: string;
		defaultUserId?: string;
	}

	let {
		api,
		sites = [],
		users = [],
		isGlobalAdmin = false,
		defaultSiteId = '',
		defaultUserId = '',
	}: Props = $props();

	let userId = $state(defaultUserId);
	let siteId = $state(defaultSiteId || (isGlobalAdmin ? '0' : String(sites[0]?.id ?? '')));
	let objectType = $state('Page');
	let action = $state('write');
	let objectId = $state('');
	let voterAttribute = $state('');
	let simulatedAuthState = $state('authenticated');

	let objectOptions = $state<any[]>([]);
	let loading = $state(false);
	let error = $state<string | null>(null);
	let result = $state<any>(null);

	let objectsSeq = 0;
	let explainSeq = 0;
	let objectSearchTimer: ReturnType<typeof setTimeout> | null = null;

	$effect(() => {
		if (!siteId && !isGlobalAdmin && sites.length > 0) {
			siteId = String(sites[0].id);
		} else if (!siteId && isGlobalAdmin) {
			siteId = '0';
		}
	});

	function stepBadge(status: string): string {
		switch (status) {
			case 'allow':
				return 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-200';
			case 'deny':
				return 'bg-red-100 text-red-900 dark:bg-red-900/40 dark:text-red-200';
			case 'warn':
				return 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200';
			default:
				return 'bg-slate-100 text-slate-800 dark:bg-slate-800 dark:text-slate-200';
		}
	}

	function scheduleObjectSearch() {
		if (objectSearchTimer !== null) {
			clearTimeout(objectSearchTimer);
		}
		objectSearchTimer = setTimeout(() => {
			objectSearchTimer = null;
			void loadObjects(objectId);
		}, 250);
	}

	async function loadObjects(search = '') {
		const seq = ++objectsSeq;
		try {
			const res = await api.searchPermissionObjects({
				objectType: objectType.toLowerCase(),
				siteId: Number(siteId) || 0,
				search: search.trim(),
			});
			if (seq !== objectsSeq) return;
			objectOptions = Array.isArray(res?.items) ? res.items : [];
		} catch {
			if (seq !== objectsSeq) return;
			objectOptions = [];
		}
	}

	async function runExplain() {
		const seq = ++explainSeq;
		loading = true;
		error = null;
		try {
			const res = await api.explainAccess({
				userId: userId ? Number(userId) : null,
				siteId: Number(siteId) || 0,
				objectType,
				action,
				objectId: objectId ? Number(objectId) : null,
				voterAttribute: voterAttribute.trim() || null,
				simulatedAuthState: userId ? simulatedAuthState : 'anonymous',
			});
			if (seq !== explainSeq) return;
			result = res;
		} catch (e: any) {
			if (seq !== explainSeq) return;
			error = e?.message ?? 'Failed to explain access decision.';
			result = null;
		} finally {
			if (seq === explainSeq) {
				loading = false;
			}
		}
	}

	onDestroy(() => {
		if (objectSearchTimer !== null) {
			clearTimeout(objectSearchTimer);
		}
	});
</script>

<div class="space-y-4">
	<form
		class="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-4 gap-3 rounded-lg border border-border bg-surface p-4"
		onsubmit={(e) => {
			e.preventDefault();
			void runExplain();
		}}
	>
		<label class="flex flex-col gap-1 text-xs text-text-muted">
			User (or Anonymous)
			<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={userId}>
				<option value="">Anonymous (ROLE_NON_MEMBER)</option>
				{#each users as u (u.id)}
					<option value={String(u.id)}>{u.username ?? `User #${u.id}`}</option>
				{/each}
			</select>
		</label>

		<label class="flex flex-col gap-1 text-xs text-text-muted">
			Site
			<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={siteId} onchange={() => void loadObjects()}>
				{#if isGlobalAdmin}
					<option value="0">Global (All Sites)</option>
				{/if}
				{#each sites as site (site.id)}
					<option value={String(site.id)}>{site.name ?? `Site #${site.id}`}</option>
				{/each}
			</select>
		</label>

		<label class="flex flex-col gap-1 text-xs text-text-muted">
			Object Type
			<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={objectType} onchange={() => void loadObjects()}>
				<option value="Page">Page</option>
				<option value="Template">Template</option>
				<option value="ReusableBlock">ReusableBlock</option>
				<option value="CustomContentEntry">CustomContentEntry</option>
				<option value="DigitalAssetFolder">DigitalAssetFolder</option>
				<option value="Taxonomy">Taxonomy</option>
				<option value="NavigationMenu">NavigationMenu</option>
				<option value="User">User</option>
				<option value="UserGroup">UserGroup</option>
				<option value="Role">Role</option>
				<option value="Site">Site</option>
				<option value="SiteGroup">SiteGroup</option>
				<option value="Application">Application</option>
				<option value="AuditLog">AuditLog</option>
				<option value="Plugin">Plugin</option>
			</select>
		</label>

		<label class="flex flex-col gap-1 text-xs text-text-muted">
			Action
			<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={action}>
				<option value="read">read</option>
				<option value="write">write</option>
				<option value="edit">edit</option>
				<option value="delete">delete</option>
				<option value="publish">publish</option>
				<option value="configure">configure</option>
			</select>
		</label>

		<label class="flex flex-col gap-1 text-xs text-text-muted">
			Object ID (optional)
			<input
				type="text"
				list="explain-object-options"
				class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text"
				placeholder="e.g. 42 or search title"
				bind:value={objectId}
				onfocus={() => void loadObjects(objectId)}
				oninput={scheduleObjectSearch}
			/>
			<datalist id="explain-object-options">
				{#each objectOptions as item (item.id)}
					<option value={String(item.id)}>{item.label} (#{item.id})</option>
				{/each}
			</datalist>
		</label>

		<label class="flex flex-col gap-1 text-xs text-text-muted">
			Simulated Auth State
			<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={simulatedAuthState} disabled={!userId}>
				<option value="authenticated">Authenticated</option>
				<option value="recent_sudo">Recent Sudo (IS_AUTHENTICATED_RECENTLY)</option>
				<option value="stale_sudo">Stale Sudo (no recent auth)</option>
				<option value="mfa_pending">MFA Pending</option>
			</select>
		</label>

		<label class="flex flex-col gap-1 text-xs text-text-muted">
			Voter Attribute (optional)
			<input
				type="text"
				class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text"
				placeholder="e.g. ROLE_EDITOR"
				bind:value={voterAttribute}
			/>
		</label>

		<div class="flex items-end">
			<button type="submit" class="admin-btn admin-btn-primary w-full text-sm" disabled={loading}>
				{loading ? 'Explaining…' : 'Explain Access'}
			</button>
		</div>
	</form>

	{#if error}
		<ErrorBoundary message={error} onRetry={runExplain} />
	{/if}

	{#if result}
		<div
			class="rounded-lg border p-4 {result.verdict === 'allow'
				? 'border-emerald-400 bg-emerald-50 dark:bg-emerald-950/30'
				: result.verdict === 'conditional'
					? 'border-amber-400 bg-amber-50 dark:bg-amber-950/30'
					: 'border-red-400 bg-red-50 dark:bg-red-950/30'}"
		>
			<div class="flex flex-wrap items-center justify-between gap-2">
				<span class="text-lg font-bold uppercase tracking-wide text-text">
					{result.verdict}
				</span>
				<span class="text-xs text-text-muted">
					{result.targetSummary?.username} &middot; {result.targetSummary?.siteName} &middot; {result.targetSummary?.objectType}{result.targetSummary?.objectId ? `#${result.targetSummary.objectId}` : ''}:{result.targetSummary?.action}
				</span>
			</div>
			<p class="mt-1 text-sm text-text">{result.primaryReason}</p>
		</div>

		<ol class="space-y-2">
			{#each result.steps ?? [] as step, i (step.id)}
				<li class="rounded-lg border border-border bg-surface p-3">
					<div class="flex flex-wrap items-center justify-between gap-2">
						<div class="font-medium text-sm text-text">
							{i + 1}. {step.title}
						</div>
						<span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase {stepBadge(step.status)}">
							{step.status}
						</span>
					</div>
					<p class="mt-1 text-xs text-text-muted">{step.summary}</p>
					<details class="mt-2">
						<summary class="cursor-pointer text-xs text-accent hover:underline">View trace details</summary>
						<pre class="mt-2 overflow-x-auto rounded bg-bg p-2 text-[11px] text-text">{JSON.stringify(step.details, null, 2)}</pre>
					</details>
				</li>
			{/each}
		</ol>
	{/if}
</div>
