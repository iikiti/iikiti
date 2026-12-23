<script lang="ts">
	import { onMount } from 'svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';
	import { formatDateTime } from '$iikiti/time/temporal.js';

	interface Props {
		api: any;
		sites?: any[];
		users?: any[];
		impersonationActivateCsrfToken?: string;
	}

	let { api, sites = [], users = [], impersonationActivateCsrfToken = '' }: Props = $props();

	let targetUserId = $state('');
	let siteId = $state('0');
	let ttlSeconds = $state(900);
	let reason = $state('');
	let starting = $state(false);
	let revokingId = $state<number | null>(null);
	let sessionsError = $state<string | null>(null);
	let actionError = $state<string | null>(null);
	let sessions = $state<any[]>([]);
	let loadingSessions = $state(true);

	function resolveAdminWebUrl(subpath: string): string {
		const base = String(api?.baseUrl ?? '/api').replace(/\/api\/?$/, '');
		return `${base}${subpath.startsWith('/') ? subpath : `/${subpath}`}`;
	}

	function formatExpiry(iso: string): string {
		try {
			return formatDateTime(iso);
		} catch {
			return iso;
		}
	}

	async function loadSessions() {
		loadingSessions = true;
		sessionsError = null;
		try {
			const res = await api.getImpersonationSessions(50);
			sessions = Array.isArray(res?.items) ? res.items : [];
		} catch (e: any) {
			sessionsError = e?.message ?? 'Failed to load impersonation sessions.';
		} finally {
			loadingSessions = false;
		}
	}

	async function startViewAs(openFrontend = false) {
		if (!targetUserId || !reason.trim()) {
			actionError = 'Select a target user and enter a reason before starting View As.';
			return;
		}
		starting = true;
		actionError = null;
		try {
			const started = await api.startImpersonation({
				targetUserId: Number(targetUserId),
				siteId: Number(siteId) || 0,
				ttlSeconds: Number(ttlSeconds),
				reason: reason.trim(),
			});

			const activateRes = await fetch(resolveAdminWebUrl('/admin/impersonation/activate'), {
				method: 'POST',
				credentials: 'include',
				headers: {
					Accept: 'application/json',
					'Content-Type': 'application/json',
					'X-CSRF-TOKEN': impersonationActivateCsrfToken,
				},
				body: JSON.stringify({ activationToken: started.activationToken }),
			});
			if (!activateRes.ok) {
				const errBody = await activateRes.json().catch(() => ({}));
				throw new Error(errBody?.error ?? 'Failed to activate View As session in browser.');
			}

			if (typeof window !== 'undefined') {
				if (openFrontend) {
					window.location.assign(resolveAdminWebUrl('/'));
				} else if (window.location.pathname === '/admin' || window.location.pathname === '/admin/') {
					window.location.hash = '#/dashboard';
					window.location.reload();
				} else {
					window.location.assign(resolveAdminWebUrl('/admin#/dashboard'));
				}
			}
		} catch (e: any) {
			actionError = e?.message ?? 'Failed to start View As impersonation.';
		} finally {
			starting = false;
		}
	}

	async function revokeSession(id: number) {
		if (revokingId !== null) return;
		revokingId = id;
		actionError = null;
		try {
			await api.revokeImpersonationSession(id);
			await loadSessions();
		} catch (e: any) {
			actionError = e?.message ?? 'Failed to revoke session.';
		} finally {
			revokingId = null;
		}
	}

	onMount(() => {
		void loadSessions();
	});
</script>

<div class="space-y-4">
	<div class="rounded-lg border border-amber-400 bg-amber-50 p-3 text-xs text-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
		<strong>Read-Only View As (ROLE_SUPER_ADMIN + Sudo Mode):</strong>
		Sessions are time-boxed, strictly read-only (<code>GET</code>/<code>HEAD</code> only), excluded from caches, and every audit log entry continues to attribute actions to your real super-admin account.
	</div>

	{#if actionError}
		<div
			class="rounded-lg border border-red-400 bg-red-50 px-3 py-2 text-sm text-red-900 dark:bg-red-950/30 dark:text-red-200"
			role="alert"
		>
			{actionError}
		</div>
	{/if}

	<form
		class="grid grid-cols-1 md:grid-cols-2 gap-3 rounded-lg border border-border bg-surface p-4"
		onsubmit={(e) => {
			e.preventDefault();
			void startViewAs(false);
		}}
	>
		<label class="flex flex-col gap-1 text-xs text-text-muted">
			Target User
			<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={targetUserId} required>
				<option value="">Select user…</option>
				{#each users as u (u.id)}
					<option value={String(u.id)}>{u.username ?? `User #${u.id}`}</option>
				{/each}
			</select>
		</label>

		<div class="grid grid-cols-2 gap-2">
			<label class="flex flex-col gap-1 text-xs text-text-muted">
				Context Site
				<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={siteId}>
					<option value="0">Global</option>
					{#each sites as site (site.id)}
						<option value={String(site.id)}>{site.name ?? `Site #${site.id}`}</option>
					{/each}
				</select>
			</label>
			<label class="flex flex-col gap-1 text-xs text-text-muted">
				Duration
				<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={ttlSeconds}>
					<option value={300}>5 minutes</option>
					<option value={900}>15 minutes</option>
					<option value={1800}>30 minutes</option>
					<option value={3600}>60 minutes</option>
				</select>
			</label>
		</div>

		<label class="md:col-span-2 flex flex-col gap-1 text-xs text-text-muted">
			Reason (audited, required)
			<input
				type="text"
				maxlength="500"
				required
				class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text"
				placeholder="e.g. Diagnosing ticket #1234 — verifying editor visibility on Page #42"
				bind:value={reason}
			/>
		</label>

		<div class="md:col-span-2 flex flex-wrap gap-2">
			<button type="submit" class="admin-btn admin-btn-primary text-sm" disabled={starting}>
				{starting ? 'Starting…' : 'Start View As (Admin SPA)'}
			</button>
			<button
				type="button"
				class="admin-btn admin-btn-secondary text-sm"
				disabled={starting}
				onclick={() => startViewAs(true)}
			>
				Start View As (Front-End Site)
			</button>
		</div>
	</form>

	{#if sessionsError}
		<ErrorBoundary message={sessionsError} onRetry={loadSessions} />
	{:else}
		<section class="rounded-lg border border-border bg-surface overflow-x-auto">
			<div class="flex items-center justify-between border-b border-border px-3 py-2">
				<h3 class="text-sm font-semibold text-text">Active &amp; Recent Sessions</h3>
				<button type="button" class="text-xs text-accent hover:underline" onclick={loadSessions}>Refresh</button>
			</div>
			{#if loadingSessions}
				<p class="p-3 text-xs text-text-muted">Loading sessions…</p>
			{:else if sessions.length === 0}
				<p class="p-3 text-xs text-text-muted">No impersonation sessions recorded yet.</p>
			{:else}
				<table class="min-w-full text-xs">
					<thead class="bg-bg text-text-muted">
						<tr>
							<th class="px-3 py-2 text-left font-medium">ID</th>
							<th class="px-3 py-2 text-left font-medium">Actor</th>
							<th class="px-3 py-2 text-left font-medium">Target</th>
							<th class="px-3 py-2 text-left font-medium">Reason</th>
							<th class="px-3 py-2 text-left font-medium">Expires</th>
							<th class="px-3 py-2 text-left font-medium">Status</th>
							<th class="px-3 py-2 text-left font-medium">Action</th>
						</tr>
					</thead>
					<tbody>
						{#each sessions as s (s.id)}
							<tr class="border-t border-border">
								<td class="px-3 py-2 text-text-muted">#{s.id}</td>
								<td class="px-3 py-2 text-text">{s.actorUsername}</td>
								<td class="px-3 py-2 font-medium text-text">{s.targetUsername}</td>
								<td class="px-3 py-2 text-text-muted max-w-xs truncate" title={s.reason}>{s.reason}</td>
								<td class="px-3 py-2 text-text-muted whitespace-nowrap" title={s.expiresAt}>{formatExpiry(s.expiresAt)}</td>
								<td class="px-3 py-2">
									{#if s.active}
										<span class="rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold text-amber-900 dark:bg-amber-900/40 dark:text-amber-200">Active</span>
									{:else}
										<span class="text-text-muted">{s.endedReason ?? 'ended'}</span>
									{/if}
								</td>
								<td class="px-3 py-2">
									{#if s.active}
										<button
											type="button"
											class="text-xs text-red-600 dark:text-red-400 hover:underline disabled:opacity-60"
											disabled={revokingId === s.id}
											onclick={() => revokeSession(s.id)}
										>
											{revokingId === s.id ? 'Revoking…' : 'Revoke'}
										</button>
									{:else}
										&mdash;
									{/if}
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			{/if}
		</section>
	{/if}
</div>
