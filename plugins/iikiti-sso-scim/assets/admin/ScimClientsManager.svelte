<script lang="ts">
	import { onMount } from 'svelte';

	interface RoleMapping {
		scimValue: string;
		targetRole: string;
		scope: 'site' | 'global';
		siteId?: number;
	}

	interface ScimClient {
		id: number;
		siteId: number;
		name: string;
		ssoProviderId: number | null;
		tokenPrefix: string;
		previousTokenExpiresAt: string | null;
		tokenLastUsedAt: string | null;
		enabled: boolean;
		allowUserAdoption: boolean;
		ssoLinkMode: 'none' | 'external_id';
		defaultRoles: string[];
		roleMappings: RoleMapping[];
		allowPrivilegedRoleMapping: boolean;
	}

	interface ScimResource {
		id: number;
		resourceType: 'User' | 'Group';
		scimId: string;
		cmsObjectId: number;
		externalId: string | null;
		ownsObject: boolean;
		active: boolean;
		updatedAt: string;
	}

	const ADMIN_API = '/api/admin/scim/clients';
	const scimBaseUrl = typeof window !== 'undefined' ? `${window.location.origin}/api/scim/v2` : '/api/scim/v2';

	let clients = $state<ScimClient[]>([]);
	let selectedClient = $state<ScimClient | null>(null);
	let resources = $state<ScimResource[]>([]);
	let loading = $state(false);
	let error = $state<string | null>(null);
	let revealedToken = $state<string | null>(null);
	let copied = $state(false);

	// Create form state
	let showCreateModal = $state(false);
	let formName = $state('');
	let formSiteId = $state(0);
	let formSsoProviderId = $state('');
	let formSsoLinkMode = $state<'none' | 'external_id'>('none');
	let formAllowAdoption = $state(false);
	let formAllowPrivileged = $state(false);
	let formDefaultRoles = $state('');
	let formRoleMappings = $state<RoleMapping[]>([]);

	// Rotate modal state
	let rotateTarget = $state<ScimClient | null>(null);
	let revokePrevious = $state(false);

	async function apiFetch<T>(url: string, init?: RequestInit): Promise<T> {
		const res = await fetch(url, {
			headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
			...init,
		});
		if (!res.ok) {
			const body = await res.json().catch(() => ({}));
			throw new Error(body.detail || body.message || `Request failed (${res.status})`);
		}
		if (res.status === 204) {
			return undefined as T;
		}
		return res.json();
	}

	async function loadClients() {
		loading = true;
		error = null;
		try {
			const data = await apiFetch<{ clients: ScimClient[] }>(ADMIN_API);
			clients = data.clients ?? [];
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load SCIM clients.';
		} finally {
			loading = false;
		}
	}

	async function selectClient(client: ScimClient) {
		selectedClient = client;
		error = null;
		try {
			const data = await apiFetch<{ resources: ScimResource[] }>(`${ADMIN_API}/${client.id}/resources`);
			resources = data.resources ?? [];
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load SCIM resources.';
		}
	}

	function addRoleMappingRow() {
		formRoleMappings = [...formRoleMappings, { scimValue: '', targetRole: 'ROLE_USER', scope: 'site' }];
	}

	function removeRoleMappingRow(index: number) {
		formRoleMappings = formRoleMappings.filter((_, i) => i !== index);
	}

	async function createClient() {
		error = null;
		try {
			const defaultRoles = formDefaultRoles
				.split(',')
				.map((s) => s.trim())
				.filter(Boolean);
			const payload: Record<string, unknown> = {
				name: formName.trim(),
				siteId: Number(formSiteId) || 0,
				ssoProviderId: formSsoProviderId.trim() ? Number(formSsoProviderId) : null,
				ssoLinkMode: formSsoLinkMode,
				allowUserAdoption: formAllowAdoption,
				defaultRoles,
				roleMappings: formRoleMappings.filter((m) => m.scimValue.trim() && m.targetRole.trim()),
			};
			if (Number(formSiteId) === 0) {
				payload.allowPrivilegedRoleMapping = formAllowPrivileged;
			}
			const created = await apiFetch<{ client: ScimClient; token: string }>(ADMIN_API, {
				method: 'POST',
				body: JSON.stringify(payload),
			});
			revealedToken = created.token;
			showCreateModal = false;
			formName = '';
			formRoleMappings = [];
			await loadClients();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to create SCIM client.';
		}
	}

	async function confirmRotateToken() {
		if (!rotateTarget) return;
		error = null;
		try {
			const result = await apiFetch<{ client: ScimClient; token: string }>(
				`${ADMIN_API}/${rotateTarget.id}/rotate-token`,
				{
					method: 'POST',
					body: JSON.stringify({ revokePrevious }),
				},
			);
			revealedToken = result.token;
			rotateTarget = null;
			revokePrevious = false;
			await loadClients();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to rotate token.';
		}
	}

	async function toggleEnabled(client: ScimClient) {
		error = null;
		try {
			await apiFetch(`${ADMIN_API}/${client.id}`, {
				method: 'PATCH',
				body: JSON.stringify({ enabled: !client.enabled }),
			});
			await loadClients();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to update client.';
		}
	}

	async function deleteClient(client: ScimClient) {
		error = null;
		try {
			await apiFetch(`${ADMIN_API}/${client.id}`, { method: 'DELETE' });
			if (selectedClient?.id === client.id) {
				selectedClient = null;
				resources = [];
			}
			await loadClients();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to delete client.';
		}
	}

	async function copyText(text: string) {
		if (typeof navigator !== 'undefined' && navigator.clipboard) {
			await navigator.clipboard.writeText(text);
			copied = true;
			setTimeout(() => (copied = false), 2000);
		}
	}

	onMount(loadClients);
</script>

<div class="scim-manager">
	<header class="scim-header">
		<div>
			<h1>SCIM 2.0 Provisioning</h1>
			<p class="scim-subtitle">
				Base URL: <code>{scimBaseUrl}</code>
				<button type="button" class="scim-btn-link" onclick={() => copyText(scimBaseUrl)}>
					{copied ? 'Copied' : 'Copy'}
				</button>
			</p>
		</div>
		<button type="button" class="scim-btn-primary" onclick={() => (showCreateModal = true)}>
			New SCIM Client
		</button>
	</header>

	{#if error}
		<div class="scim-alert scim-alert-error" role="alert">{error}</div>
	{/if}

	{#if revealedToken}
		<div class="scim-alert scim-alert-token" role="status">
			<strong>One-time Bearer Token (shown once):</strong>
			<code>{revealedToken}</code>
			<button type="button" onclick={() => copyText(revealedToken ?? '')}>Copy Token</button>
			<button type="button" onclick={() => (revealedToken = null)}>Dismiss</button>
		</div>
	{/if}

	{#if loading}
		<p>Loading SCIM clients…</p>
	{:else if clients.length === 0}
		<p>No SCIM clients configured yet.</p>
	{:else}
		<table class="scim-table">
			<thead>
				<tr>
					<th>Name</th>
					<th>Scope</th>
					<th>Token Prefix</th>
					<th>Status</th>
					<th>Last Used</th>
					<th>Actions</th>
				</tr>
			</thead>
			<tbody>
				{#each clients as client (client.id)}
					<tr>
						<td>
							<button type="button" class="scim-btn-link" onclick={() => selectClient(client)}>
								{client.name}
							</button>
						</td>
						<td>{client.siteId === 0 ? 'Global' : `Site #${client.siteId}`}</td>
						<td><code>{client.tokenPrefix}…</code></td>
						<td>{client.enabled ? 'Enabled' : 'Disabled'}</td>
						<td>{client.tokenLastUsedAt ?? 'Never'}</td>
						<td class="scim-actions">
							<button type="button" onclick={() => toggleEnabled(client)}>
								{client.enabled ? 'Disable' : 'Enable'}
							</button>
							<button type="button" onclick={() => (rotateTarget = client)}>Rotate Token</button>
							<button type="button" onclick={() => deleteClient(client)}>Delete</button>
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{/if}

	{#if selectedClient}
		<section class="scim-resources">
			<h2>Provisioned Resources — {selectedClient.name}</h2>
			{#if resources.length === 0}
				<p>No synced users or groups yet.</p>
			{:else}
				<table class="scim-table">
					<thead>
						<tr>
							<th>Type</th>
							<th>SCIM ID</th>
							<th>External ID</th>
							<th>CMS ID</th>
							<th>Active</th>
							<th>Last Synced</th>
						</tr>
					</thead>
					<tbody>
						{#each resources as res (res.id)}
							<tr>
								<td>{res.resourceType}</td>
								<td><code>{res.scimId}</code></td>
								<td>{res.externalId ?? '—'}</td>
								<td>{res.cmsObjectId}</td>
								<td>{res.active ? 'Yes' : 'No'}</td>
								<td>{res.updatedAt}</td>
							</tr>
						{/each}
					</tbody>
				</table>
			{/if}
		</section>
	{/if}

	{#if showCreateModal}
		<div class="scim-modal-backdrop" role="dialog" aria-modal="true" aria-label="Create SCIM Client">
			<div class="scim-modal">
				<h2>Create SCIM Client</h2>
				<label>Name <input type="text" bind:value={formName} required /></label>
				<label>Site ID (0 = Global) <input type="number" min="0" bind:value={formSiteId} /></label>
				<label>SSO Provider ID (optional) <input type="text" bind:value={formSsoProviderId} /></label>
				<label>
					SSO Link Mode
					<select bind:value={formSsoLinkMode}>
						<option value="none">Verified Email (Entra ID)</option>
						<option value="external_id">External ID (Okta)</option>
					</select>
				</label>
				<label><input type="checkbox" bind:checked={formAllowAdoption} /> Allow adopting existing users</label>
				{#if Number(formSiteId) === 0}
					<label>
						<input type="checkbox" bind:checked={formAllowPrivileged} />
						Allow privileged role mapping (ROLE_SUPER_ADMIN / ROLE_SYSTEM)
					</label>
				{/if}
				<label>Default Roles (comma-separated) <input type="text" bind:value={formDefaultRoles} /></label>

				<div class="scim-mappings">
					<h3>Role Mappings</h3>
					{#each formRoleMappings as mapping, idx (idx)}
						<div class="scim-mapping-row">
							<input placeholder="SCIM role value" bind:value={mapping.scimValue} />
							<input placeholder="Target ROLE_*" bind:value={mapping.targetRole} />
							<select bind:value={mapping.scope}>
								<option value="site">site</option>
								{#if Number(formSiteId) === 0}
									<option value="global">global</option>
								{/if}
							</select>
							<button type="button" onclick={() => removeRoleMappingRow(idx)}>Remove</button>
						</div>
					{/each}
					<button type="button" onclick={addRoleMappingRow}>Add Role Mapping</button>
				</div>

				<div class="scim-modal-actions">
					<button type="button" onclick={() => (showCreateModal = false)}>Cancel</button>
					<button type="button" class="scim-btn-primary" onclick={createClient}>Create</button>
				</div>
			</div>
		</div>
	{/if}

	{#if rotateTarget}
		<div class="scim-modal-backdrop" role="dialog" aria-modal="true" aria-label="Rotate SCIM Token">
			<div class="scim-modal">
				<h2>Rotate Token — {rotateTarget.name}</h2>
				<label>
					<input type="checkbox" bind:checked={revokePrevious} />
					Revoke previous token immediately (skip 24 h grace window)
				</label>
				<div class="scim-modal-actions">
					<button type="button" onclick={() => (rotateTarget = null)}>Cancel</button>
					<button type="button" class="scim-btn-primary" onclick={confirmRotateToken}>Rotate</button>
				</div>
			</div>
		</div>
	{/if}
</div>

<style>
	.scim-manager { padding: 1.5rem; }
	.scim-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; }
	.scim-table { width: 100%; border-collapse: collapse; margin-top: 1rem; }
	.scim-table th, .scim-table td { padding: 0.5rem 0.75rem; border-bottom: 1px solid #e5e7eb; text-align: left; }
	.scim-alert { padding: 0.75rem 1rem; border-radius: 0.375rem; margin-bottom: 1rem; }
	.scim-alert-error { background: #fee2e2; color: #991b1b; }
	.scim-alert-token { background: #ecfdf5; color: #065f46; display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap; }
	.scim-modal-backdrop { position: fixed; inset: 0; background: rgba(0, 0, 0, 0.45); display: flex; align-items: center; justify-content: center; z-index: 50; }
	.scim-modal { background: #fff; padding: 1.5rem; border-radius: 0.5rem; width: min(36rem, 95vw); display: flex; flex-direction: column; gap: 0.75rem; }
	.scim-modal-actions { display: flex; justify-content: flex-end; gap: 0.5rem; margin-top: 0.5rem; }
	.scim-mapping-row { display: flex; gap: 0.5rem; margin-bottom: 0.5rem; }
	.scim-actions { display: flex; gap: 0.5rem; }
</style>
