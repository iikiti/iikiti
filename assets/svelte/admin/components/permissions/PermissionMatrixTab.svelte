<script lang="ts">
	import { onMount } from 'svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';

	interface Props {
		api: any;
		sites?: any[];
		users?: any[];
		isGlobalAdmin?: boolean;
		defaultSiteId?: string;
		defaultUserId?: string;
		onMeta?: (meta: { isGlobalAdmin?: boolean; canImpersonate?: boolean; siteId?: number }) => void;
	}

	let {
		api,
		sites = [],
		users = [],
		isGlobalAdmin = false,
		defaultSiteId = '',
		defaultUserId = '',
		onMeta,
	}: Props = $props();

	let siteId = $state(defaultSiteId);
	let userId = $state(defaultUserId);
	let search = $state('');
	let objectType = $state('');
	let loading = $state(true);
	let error = $state<string | null>(null);
	let matrix = $state<any>(null);
	let availableObjectTypes = $state<string[]>([]);

	let loadSeq = 0;
	let searchTimer: ReturnType<typeof setTimeout> | null = null;

	function badgeClass(provenance: string): string {
		switch (provenance) {
			case 'system_override':
				return 'bg-purple-100 text-purple-900 dark:bg-purple-900/40 dark:text-purple-200';
			case 'default':
				return 'bg-slate-100 text-slate-800 dark:bg-slate-800 dark:text-slate-200';
			case 'custom':
				return 'bg-blue-100 text-blue-900 dark:bg-blue-900/40 dark:text-blue-200';
			case 'wildcard':
				return 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200';
			case 'inherited':
				return 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-200';
			default:
				return 'bg-surface-hover text-text-muted';
		}
	}

	function scheduleSearch() {
		if (searchTimer !== null) {
			clearTimeout(searchTimer);
		}
		searchTimer = setTimeout(() => {
			searchTimer = null;
			void loadMatrix();
		}, 250);
	}

	async function loadMatrix() {
		const seq = ++loadSeq;
		loading = true;
		error = null;
		try {
			const res = await api.getPermissionMatrix({
				siteId,
				userId,
				search,
				objectType,
			});
			if (seq !== loadSeq) return;
			matrix = res;
			if (Array.isArray(res?.objectTypes) && res.objectTypes.length > 0) {
				availableObjectTypes = res.objectTypes;
			}
			if (!siteId && typeof res?.siteId === 'number') {
				siteId = String(res.siteId);
			}
			onMeta?.({
				isGlobalAdmin: Boolean(res?.isGlobalAdmin),
				canImpersonate: Boolean(res?.canImpersonate),
				siteId: typeof res?.siteId === 'number' ? res.siteId : undefined,
			});
		} catch (e: any) {
			if (seq !== loadSeq) return;
			error = e?.message ?? 'Failed to load permission matrix.';
			matrix = null;
		} finally {
			if (seq === loadSeq) {
				loading = false;
			}
		}
	}

	onMount(() => {
		void loadMatrix();
		return () => {
			if (searchTimer !== null) {
				clearTimeout(searchTimer);
			}
		};
	});
</script>

<div class="space-y-4">
	<div class="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-3">
		<label class="flex flex-col gap-1 text-xs text-text-muted">
			Site Scope
			<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={siteId} onchange={loadMatrix}>
				{#if isGlobalAdmin}
					<option value="0">Global (All Sites)</option>
				{/if}
				{#each sites as site (site.id)}
					<option value={String(site.id)}>{site.name ?? `Site #${site.id}`}</option>
				{/each}
			</select>
		</label>

		<label class="flex flex-col gap-1 text-xs text-text-muted">
			Highlight User
			<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={userId} onchange={loadMatrix}>
				<option value="">None</option>
				{#each users as u (u.id)}
					<option value={String(u.id)}>{u.username ?? `User #${u.id}`}</option>
				{/each}
			</select>
		</label>

		<label class="flex flex-col gap-1 text-xs text-text-muted">
			Object Type
			<select class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text" bind:value={objectType} onchange={loadMatrix}>
				<option value="">All Object Types</option>
				{#each availableObjectTypes as type (type)}
					<option value={type}>{type}</option>
				{/each}
			</select>
		</label>

		<label class="flex flex-col gap-1 text-xs text-text-muted flex-1 min-w-[180px]">
			Filter Roles / Groups
			<input
				type="search"
				class="rounded border border-border bg-bg px-2 py-1.5 text-sm text-text"
				placeholder="Search name or ROLE_..."
				bind:value={search}
				oninput={scheduleSearch}
			/>
		</label>

		<button type="button" class="admin-btn admin-btn-secondary text-sm" onclick={loadMatrix}>
			Refresh
		</button>
	</div>

	<div class="flex flex-wrap items-center justify-between gap-2 text-xs text-text-muted">
		<div class="flex flex-wrap gap-2">
			<span class="rounded px-2 py-0.5 {badgeClass('default')}">Default</span>
			<span class="rounded px-2 py-0.5 {badgeClass('custom')}">Custom</span>
			<span class="rounded px-2 py-0.5 {badgeClass('inherited')}">Inherited</span>
			<span class="rounded px-2 py-0.5 {badgeClass('wildcard')}">Wildcard</span>
			<span class="rounded px-2 py-0.5 {badgeClass('system_override')}">System *</span>
		</div>
		<div class="flex gap-3">
			<a href="#/roles" class="text-accent hover:underline">Edit Roles &rarr;</a>
			<a href="#/user-groups" class="text-accent hover:underline">Edit User Groups &rarr;</a>
			<a href="#/users" class="text-accent hover:underline">Manage Users &rarr;</a>
		</div>
	</div>

	{#if error}
		<ErrorBoundary message={error} onRetry={loadMatrix} />
	{:else if loading}
		<LoadingState label="Building ACL matrix…" />
	{:else if matrix}
		{#if matrix.highlightUser}
			<div class="rounded-lg border border-accent/40 bg-accent/5 p-3 text-sm">
				<div class="font-semibold text-text">
					Highlighted User: {matrix.highlightUser.username}
					<span class="ml-2 text-xs font-normal text-text-muted">
						({matrix.highlightUser.isActive ? 'Active' : 'Deactivated'}, MFA: {matrix.highlightUser.isMfaEnabled ? 'On' : 'Off'})
					</span>
				</div>
				<div class="mt-1 text-xs text-text-muted">
					Reachable Roles: {(matrix.highlightUser.reachableRoles ?? []).join(', ') || 'None'}
				</div>
				<div class="mt-1 text-xs text-text-muted">
					Group Memberships:
					{#if (matrix.highlightUser.groupMemberships ?? []).length === 0}
						None
					{:else}
						{#each matrix.highlightUser.groupMemberships as m (m.groupId)}
							<span class="mr-2 inline-block rounded bg-surface px-1.5 py-0.5 border border-border">
								#{m.groupId} ({(m.sources ?? []).join(', ')})
							</span>
						{/each}
					{/if}
				</div>
			</div>
		{/if}

		<section class="rounded-lg border border-border bg-surface overflow-x-auto">
			<div class="border-b border-border px-3 py-2 text-sm font-semibold text-text">
				Role Permission Templates ({matrix.siteName})
			</div>
			<table class="min-w-full text-xs">
				<thead class="bg-bg text-text-muted">
					<tr>
						<th class="sticky left-0 z-10 bg-bg px-3 py-2 text-left font-medium">Role</th>
						{#each matrix.filteredObjectTypes ?? [] as type (type)}
							<th class="px-2 py-2 text-left font-medium whitespace-nowrap">{type}</th>
						{/each}
					</tr>
				</thead>
				<tbody>
					{#each matrix.roles ?? [] as role (role.value)}
						{@const isHighlighted = matrix.highlightUser?.reachableRoles?.includes(role.value)}
						<tr class="border-t border-border {isHighlighted ? 'bg-accent/5' : ''}">
							<td class="sticky left-0 z-10 bg-surface px-3 py-2 font-medium text-text whitespace-nowrap {isHighlighted ? 'border-l-2 border-l-accent' : ''}">
								<div>{role.name}</div>
								<div class="text-[11px] font-normal text-text-muted">{role.value}</div>
							</td>
							{#each matrix.filteredObjectTypes ?? [] as type (type)}
								{@const entries = role.cells?.[type] ?? []}
								<td class="px-2 py-2 align-top">
									{#if entries.length === 0}
										<span class="text-text-muted/40">&mdash;</span>
									{:else}
										<div class="flex flex-wrap gap-1">
											{#each entries as entry (`${entry.action}-${entry.sourceRole}`)}
												<span
													class="rounded px-1.5 py-0.5 text-[11px] {badgeClass(entry.provenance)}"
													title="Source: {entry.sourceRole} ({entry.provenance})"
												>
													{entry.action}
												</span>
											{/each}
										</div>
									{/if}
								</td>
							{/each}
						</tr>
					{/each}
				</tbody>
			</table>
		</section>

		<section class="rounded-lg border border-border bg-surface overflow-x-auto">
			<div class="border-b border-border px-3 py-2 text-sm font-semibold text-text">
				UserGroup ACL Rules
			</div>
			{#if (matrix.userGroups ?? []).length === 0}
				<p class="p-3 text-sm text-text-muted">No user groups in this site scope.</p>
			{:else}
				<table class="min-w-full text-xs">
					<thead class="bg-bg text-text-muted">
						<tr>
							<th class="px-3 py-2 text-left font-medium">Group</th>
							<th class="px-3 py-2 text-left font-medium">Scope</th>
							<th class="px-3 py-2 text-left font-medium">Members</th>
							<th class="px-3 py-2 text-left font-medium">ACL Rules</th>
						</tr>
					</thead>
					<tbody>
						{#each matrix.userGroups ?? [] as group (group.id)}
							{@const isMember = matrix.highlightUser?.groupIds?.includes(group.id)}
							<tr class="border-t border-border {isMember ? 'bg-accent/5' : ''}">
								<td class="px-3 py-2 font-medium text-text {isMember ? 'border-l-2 border-l-accent' : ''}">
									<div>{group.label || group.name}</div>
									<div class="text-[11px] font-normal text-text-muted">#{group.id} &middot; {group.name}</div>
								</td>
								<td class="px-3 py-2 text-text-muted">
									{group.scope === 'global' ? 'Global' : `Site #${group.siteId}`}
								</td>
								<td class="px-3 py-2 text-text-muted">{group.memberCount}</td>
								<td class="px-3 py-2">
									{#if (group.rules ?? []).length === 0}
										<span class="text-text-muted">No explicit ACL rules</span>
									{:else}
										<div class="flex flex-wrap gap-1.5">
											{#each group.rules as rule (`${rule.objectType}-${rule.objectId}`)}
												<span
													class="rounded border px-2 py-0.5 {rule.blockedByGlobalGuard ? 'border-red-400 bg-red-50 text-red-800 dark:bg-red-900/30 dark:text-red-200 line-through' : 'border-border bg-bg text-text'}"
													title={rule.blockedReason ?? ''}
												>
													{rule.objectType}:{rule.objectId} &rarr; [{(rule.actions ?? []).join(', ')}]
													{#if rule.blockedByGlobalGuard}
														<span class="ml-1 no-underline font-semibold">(Blocked)</span>
													{/if}
												</span>
											{/each}
										</div>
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
