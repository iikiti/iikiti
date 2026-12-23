<script lang="ts">
	import { onMount } from 'svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import type { RoleResource } from '$types/index';

	interface Props {
		api: any;
		debug?: boolean;
	}

	let { api, debug = false }: Props = $props();

	let roles: RoleResource[] = $state([]);
	let loading = $state(true);
	let error: string | null = $state(null);

	async function load() {
		loading = true;
		error = null;
		try {
			roles = await api.getRoles();
		} catch (e: any) {
			error = e.message ?? 'Failed to load roles';
		} finally {
			loading = false;
		}
	}

	onMount(load);

	function toggleHidden(role: RoleResource) {
		const updated = { ...role, isHidden: !role.isHidden };
		api.updateRole(role.id, updated).then(() => {
			roles = roles.map((r) => (r.id === role.id ? updated : r));
		});
	}

	function permissionString(perms: Record<string, string[]>): string {
		return Object.entries(perms)
			.map(([type, actions]) => `${type}: ${actions.join(', ')}`)
			.join('; ');
	}
</script>

<PageHeader
	title="Roles & Permissions"
	description="Manage role definitions and their permission templates. Default permissions are immutable; only custom permissions can be modified."
>
	{#snippet actions()}
		<a
			href="#/security/permissions-debug"
			class="admin-btn admin-btn-secondary text-xs"
		>
			Debug Permissions
		</a>
	{/snippet}
</PageHeader>

{#if error}
	<ErrorBoundary message={error} onRetry={load} />
{:else if loading}
	<LoadingState label="Loading roles…" />
{:else}
	{#snippet customPermissionsCell(role: RoleResource)}
		<button
			class="text-xs text-accent hover:text-accent-hover"
			onclick={() => api.updateRole(role.id, { ...role, customPermissions: { ...role.customPermissions, profile: ['read'] } })}
		>
			Edit custom permissions
		</button>
	{/snippet}

	{#snippet hiddenCell(role: RoleResource)}
		{#if !role.isDefault}
			<button
				class="text-xs text-text-muted hover:text-text"
				onclick={() => toggleHidden(role)}
			>
				{role.isHidden ? 'Show' : 'Hide'}
			</button>
		{:else}
			&mdash;
		{/if}
	{/snippet}

	<DataTable
		data={roles}
		columns={[
			{ key: 'name', label: 'Role', cellClass: 'font-medium text-text' },
			{ key: 'value', label: 'Value', cellClass: 'text-sm text-text-muted' },
			{
				key: 'defaultPermissions',
				label: 'Default Permissions',
				cellClass: 'text-xs text-text-muted',
				render: (_v, role) => permissionString(role.defaultPermissions),
				sortValue: (role) => permissionString(role.defaultPermissions),
			},
			{ key: 'customPermissions', label: 'Custom Permissions', sortable: false, cell: customPermissionsCell },
			{
				key: 'isDefault',
				label: 'System',
				render: (_v, role) => (role.isDefault ? 'Yes' : 'No'),
				sortValue: (role) => (role.isDefault ? 1 : 0),
			},
			{ key: 'isHidden', label: 'Hidden', sortable: false, cell: hiddenCell },
		]}
		rowKey={(role) => role.id}
		emptyMessage="No roles found."
	/>
{/if}
