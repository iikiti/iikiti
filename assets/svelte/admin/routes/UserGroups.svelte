<script lang="ts">
	import { onMount } from 'svelte';
	import DataTable from '$components/DataTable.svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';
	import type { PagedResult, UserGroupResource } from '$types/index';

	interface Props {
		api: any;
		debug?: boolean;
	}

	let { api, debug = false }: Props = $props();

	let groups: PagedResult<UserGroupResource> | null = $state(null);
	let loading = $state(true);
	let error: string | null = $state(null);

	let selectedGroup: UserGroupResource | null = $state(null);
	let members: Array<{ userId: number; username: string | null; sources: string[]; joinedAt: string }> = $state([]);
	let membersLoading = $state(false);
	let addUserIdsInput = $state('');
	let memberError: string | null = $state(null);

	const columns = [
		{ key: 'id', label: 'ID' },
		{ key: 'name', label: 'Name' },
		{ key: 'label', label: 'Label' },
		{
			key: 'isSystem',
			label: 'System',
			render: (val: any) => (val ? 'Yes' : 'No'),
		},
		{
			key: 'isHidden',
			label: 'Hidden',
			render: (val: any) => (val ? 'Yes' : 'No'),
		},
		{
			key: 'userCount',
			label: 'Members',
		},
	];

	async function load() {
		loading = true;
		error = null;
		try {
			groups = await api.getUserGroups();
		} catch (e: any) {
			error = e.message ?? 'Failed to load user groups';
		} finally {
			loading = false;
		}
	}

	async function openGroup(row: UserGroupResource) {
		selectedGroup = row;
		await loadMembers();
	}

	async function loadMembers() {
		if (!selectedGroup?.id) return;
		membersLoading = true;
		memberError = null;
		try {
			const data = await api.getUserGroupMembers(selectedGroup.id);
			members = data?.items ?? [];
		} catch (e: any) {
			memberError = e.message ?? 'Failed to load group members';
		} finally {
			membersLoading = false;
		}
	}

	async function addMembers() {
		if (!selectedGroup?.id || !addUserIdsInput.trim()) return;
		const ids = addUserIdsInput
			.split(',')
			.map((s) => Number.parseInt(s.trim(), 10))
			.filter((n) => Number.isFinite(n) && n > 0);
		if (ids.length === 0) return;
		memberError = null;
		try {
			await api.addUserGroupMembers(selectedGroup.id, ids);
			addUserIdsInput = '';
			await loadMembers();
			await load();
		} catch (e: any) {
			memberError = e.message ?? 'Failed to add members';
		}
	}

	async function removeMember(userId: number) {
		if (!selectedGroup?.id) return;
		memberError = null;
		try {
			const res = await api.removeUserGroupMember(selectedGroup.id, userId);
			if (res?.retainedViaSso) {
				memberError = `Removed manual membership for user #${userId}, but membership is still retained via SSO.`;
			}
			await loadMembers();
			await load();
		} catch (e: any) {
			memberError = e.message ?? 'Failed to remove member';
		}
	}

	onMount(load);
</script>

<PageHeader title="User Groups" description="Manage user groups and manual or SSO-synced memberships." />

{#if error}
	<ErrorBoundary message={error} onRetry={load} />
{:else if loading}
	<LoadingState label="Loading user groups…" />
{:else}
	<DataTable
		data={groups ?? { members: [], totalItems: 0, itemsPerPage: 25, currentPage: 1 }}
		{columns}
		onRowClick={openGroup}
	/>

	{#if selectedGroup}
		<section class="admin-card mt-6 p-5 space-y-4">
			<div class="flex items-center justify-between">
				<h2 class="text-base font-semibold">Members of {selectedGroup.label || selectedGroup.name} (#{selectedGroup.id})</h2>
				<button type="button" class="admin-link" onclick={() => (selectedGroup = null)}>Close</button>
			</div>

			<div class="flex items-center gap-2">
				<input
					type="text"
					class="admin-input"
					placeholder="User IDs (comma-separated)"
					bind:value={addUserIdsInput}
				/>
				<button type="button" class="admin-btn admin-btn-primary" onclick={addMembers}>Add Members</button>
			</div>

			{#if memberError}
				<div class="text-sm text-danger">{memberError}</div>
			{/if}

			{#if membersLoading}
				<LoadingState label="Loading members…" />
			{:else if members.length === 0}
				<p class="text-sm text-text-muted">No members in this group yet.</p>
			{:else}
				<ul class="divide-y divide-border text-sm">
					{#each members as m (m.userId)}
						<li class="py-2 flex items-center justify-between gap-4">
							<div>
								<span class="font-medium">{m.username ?? `User #${m.userId}`}</span>
								<span class="text-text-muted ml-2">#{m.userId}</span>
								{#each m.sources as src (src)}
									<span class="ml-2 text-xs px-2 py-0.5 rounded bg-surface-subtle">
										{src === 'manual' ? 'Manual' : src.toUpperCase()}
									</span>
								{/each}
							</div>
							{#if m.sources.includes('manual')}
								<button type="button" class="admin-link text-danger" onclick={() => removeMember(m.userId)}>
									Remove manual
								</button>
							{/if}
						</li>
					{/each}
				</ul>
			{/if}
		</section>
	{/if}
{/if}
