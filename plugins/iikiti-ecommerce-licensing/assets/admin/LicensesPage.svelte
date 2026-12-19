<script lang="ts">
	import { onMount } from 'svelte';

	type ApiClient = {
		get<T = Record<string, unknown>>(path: string): Promise<T>;
		post<T = Record<string, unknown>>(path: string, body?: unknown): Promise<T>;
		patch<T = Record<string, unknown>>(path: string, body?: unknown): Promise<T>;
		delete<T = Record<string, unknown>>(path: string): Promise<T>;
	};
	type Tab = 'licenses' | 'policies' | 'keys';

	type ActivationRow = {
		id: number;
		deviceLabel: string;
		activatedAt: string;
		lastHeartbeatAt: string;
	};

	type LicenseRow = {
		id: number;
		maskedKey: string;
		customerEmail: string;
		state: string;
		activeSeatsCount: number;
		maxSeats: number | null;
		expiresAt: string | null;
		orderId: number | null;
		activations: ActivationRow[];
	};

	type PolicyRow = {
		id: number;
		productId: number;
		variantId: number | null;
		keyPrefix: string;
		maxSeats: number | null;
		activationMode: string;
		validityDays: number | null;
		offlineLeaseTtlSeconds: number;
		allowCustomerDeactivation: boolean;
		includeKeyInEmail: boolean;
		enabled: boolean;
	};

	type SigningKeyRow = {
		kid: string;
		alg: string;
		crv: string;
		status: string;
		createdAt: string;
		rotatedAt: string | null;
	};

	let { api }: { api: ApiClient } = $props();

	let activeTab = $state<Tab>('licenses');
	let licenses = $state<LicenseRow[]>([]);
	let policies = $state<PolicyRow[]>([]);
	let signingKeys = $state<SigningKeyRow[]>([]);
	let error = $state('');
	let status = $state('');
	let issuedKey = $state('');
	let busy = $state(false);
	let loading = $state(true);

	let newPolicyProductId = $state('');
	let newPolicyPrefix = $state('LIC');
	let newPolicyMaxSeats = $state('3');
	let newPolicyValidityDays = $state('365');
	let newPolicyLeaseTtl = $state('604800');

	let issuePolicyId = $state('');
	let issueEmail = $state('');

	function errorMessage(err: unknown, fallback: string): string {
		if (err instanceof Error && err.message) {
			return err.message;
		}
		return fallback;
	}

	async function loadLicenses(): Promise<void> {
		try {
			const data = await api.get<{ licenses?: LicenseRow[] }>('/admin/ecommerce/licenses');
			licenses = Array.isArray(data?.licenses) ? data.licenses : [];
		} catch (err) {
			error = errorMessage(err, 'Failed to load licenses.');
		}
	}

	async function loadPolicies(): Promise<void> {
		try {
			const data = await api.get<{ policies?: PolicyRow[] }>('/admin/ecommerce/licenses/policies');
			policies = Array.isArray(data?.policies) ? data.policies : [];
		} catch (err) {
			error = errorMessage(err, 'Failed to load license policies.');
		}
	}

	async function loadSigningKeys(): Promise<void> {
		try {
			const data = await api.get<{ keys?: SigningKeyRow[] }>('/admin/ecommerce/licenses/signing-keys');
			signingKeys = Array.isArray(data?.keys) ? data.keys : [];
		} catch (err) {
			error = errorMessage(err, 'Failed to load signing keys.');
		}
	}

	async function licenseAction(id: number, action: 'suspend' | 'reactivate' | 'revoke'): Promise<void> {
		if (busy) return;
		if (action === 'revoke' && !confirm(`Revoke license #${id}? This cannot be undone.`)) {
			return;
		}
		error = '';
		status = '';
		busy = true;
		try {
			await api.post(`/admin/ecommerce/licenses/${id}/${action}`, {});
			status = `License #${id} updated (${action}).`;
			await loadLicenses();
		} catch (err) {
			error = errorMessage(err, 'Action failed.');
		} finally {
			busy = false;
		}
	}

	async function deactivateSeat(licenseId: number, activationId: number): Promise<void> {
		if (busy) return;
		if (!confirm(`Deactivate seat #${activationId} on license #${licenseId}?`)) {
			return;
		}
		error = '';
		status = '';
		busy = true;
		try {
			await api.post(`/admin/ecommerce/licenses/${licenseId}/activations/${activationId}/deactivate`, {});
			status = `Deactivated seat #${activationId}.`;
			await loadLicenses();
		} catch (err) {
			error = errorMessage(err, 'Failed to deactivate seat.');
		} finally {
			busy = false;
		}
	}

	async function createPolicy(): Promise<void> {
		if (busy) return;
		error = '';
		status = '';
		const productId = Number.parseInt(newPolicyProductId, 10);
		if (!Number.isFinite(productId) || productId <= 0) {
			error = 'Enter a valid Product ID.';
			return;
		}
		const maxSeats = newPolicyMaxSeats !== '' && newPolicyMaxSeats !== null ? Number.parseInt(String(newPolicyMaxSeats), 10) : null;
		const validityDays = newPolicyValidityDays !== '' && newPolicyValidityDays !== null ? Number.parseInt(String(newPolicyValidityDays), 10) : null;
		const offlineLeaseTtlSeconds = newPolicyLeaseTtl !== '' && newPolicyLeaseTtl !== null ? Number.parseInt(String(newPolicyLeaseTtl), 10) : 0;

		busy = true;
		try {
			await api.post('/admin/ecommerce/licenses/policies', {
				productId,
				keyPrefix: newPolicyPrefix || 'LIC',
				maxSeats: maxSeats !== null && Number.isFinite(maxSeats) ? maxSeats : null,
				validityDays: validityDays !== null && Number.isFinite(validityDays) ? validityDays : null,
				offlineLeaseTtlSeconds: Number.isFinite(offlineLeaseTtlSeconds) ? offlineLeaseTtlSeconds : 0,
			});
			newPolicyProductId = '';
			status = 'License policy created.';
			await loadPolicies();
		} catch (err) {
			error = errorMessage(err, 'Failed to create policy.');
		} finally {
			busy = false;
		}
	}

	async function deletePolicy(id: number): Promise<void> {
		if (busy) return;
		if (!confirm(`Delete license policy #${id}?`)) {
			return;
		}
		error = '';
		status = '';
		busy = true;
		try {
			await api.delete(`/admin/ecommerce/licenses/policies/${id}`);
			status = `License policy #${id} deleted.`;
			await loadPolicies();
		} catch (err) {
			error = errorMessage(err, 'Failed to delete policy.');
		} finally {
			busy = false;
		}
	}

	async function issueManualLicense(): Promise<void> {
		if (busy) return;
		error = '';
		status = '';
		issuedKey = '';
		const policyId = Number.parseInt(issuePolicyId, 10);
		if (!Number.isFinite(policyId) || policyId <= 0 || !issueEmail.trim()) {
			error = 'Policy ID and customer email are required.';
			return;
		}
		busy = true;
		try {
			const data = await api.post<{ licenseKey?: string }>('/admin/ecommerce/licenses/issue', {
				policyId,
				customerEmail: issueEmail.trim(),
			});
			issuedKey = data?.licenseKey ?? '';
			status = 'License issued.';
			await loadLicenses();
		} catch (err) {
			error = errorMessage(err, 'Failed to issue license.');
		} finally {
			busy = false;
		}
	}

	async function rotateSigningKey(): Promise<void> {
		if (busy) return;
		if (!confirm('Rotate the active Ed25519 signing key? Previously issued leases remain verifiable by the previous key.')) {
			return;
		}
		error = '';
		status = '';
		busy = true;
		try {
			await api.post('/admin/ecommerce/licenses/signing-keys/rotate', {});
			status = 'Ed25519 signing key rotated.';
			await loadSigningKeys();
		} catch (err) {
			error = errorMessage(err, 'Failed to rotate signing key.');
		} finally {
			busy = false;
		}
	}

	onMount(() => {
		void Promise.all([loadLicenses(), loadPolicies(), loadSigningKeys()]).finally(() => {
			loading = false;
		});
	});
</script>

<div class="p-6 space-y-6">
	<header class="flex items-center justify-between">
		<div>
			<h1 class="text-2xl font-semibold">Software Licenses</h1>
			<p class="text-sm text-gray-600">Manage license keys, seat activations, product policies, and Ed25519 offline signing keys.</p>
		</div>
	</header>

	<div class="flex gap-2 border-b pb-2" role="tablist" aria-label="Licensing tabs">
		<button
			type="button"
			role="tab"
			aria-selected={activeTab === 'licenses'}
			class="px-3 py-1.5 rounded {activeTab === 'licenses' ? 'bg-gray-900 text-white' : 'bg-gray-100'}"
			onclick={() => (activeTab = 'licenses')}
		>
			Licenses ({licenses.length})
		</button>
		<button
			type="button"
			role="tab"
			aria-selected={activeTab === 'policies'}
			class="px-3 py-1.5 rounded {activeTab === 'policies' ? 'bg-gray-900 text-white' : 'bg-gray-100'}"
			onclick={() => (activeTab = 'policies')}
		>
			Policies ({policies.length})
		</button>
		<button
			type="button"
			role="tab"
			aria-selected={activeTab === 'keys'}
			class="px-3 py-1.5 rounded {activeTab === 'keys' ? 'bg-gray-900 text-white' : 'bg-gray-100'}"
			onclick={() => (activeTab = 'keys')}
		>
			Signing Keys ({signingKeys.length})
		</button>
	</div>

	{#if error}
		<div role="alert" class="p-3 rounded bg-red-50 text-red-800 border border-red-200 text-sm">{error}</div>
	{/if}
	{#if status}
		<div role="status" class="p-3 rounded bg-green-50 text-green-800 border border-green-200 text-sm">{status}</div>
	{/if}
	{#if issuedKey}
		<div role="status" class="p-3 rounded bg-blue-50 text-blue-900 border border-blue-200 text-sm">
			Issued key (copy now): <code class="font-mono font-semibold">{issuedKey}</code>
		</div>
	{/if}

	{#if activeTab === 'licenses'}
		<section class="border rounded p-4 space-y-3">
			<h2 class="font-medium">Issue Manual License</h2>
			<div class="flex flex-wrap gap-3 items-end">
				<label class="flex flex-col gap-1 text-xs text-gray-700">
					<span>Policy ID</span>
					<input
						class="border rounded px-2 py-1 text-sm"
						type="number"
						placeholder="Policy ID"
						aria-label="Policy ID"
						bind:value={issuePolicyId}
					/>
				</label>
				<label class="flex flex-col gap-1 text-xs text-gray-700">
					<span>Customer Email</span>
					<input
						class="border rounded px-2 py-1 text-sm w-64"
						type="email"
						placeholder="customer@example.com"
						aria-label="Customer Email"
						bind:value={issueEmail}
					/>
				</label>
				<button
					type="button"
					disabled={busy}
					class="px-3 py-1.5 rounded bg-gray-900 text-white text-sm disabled:opacity-50"
					onclick={issueManualLicense}
				>
					Issue License
				</button>
			</div>
		</section>

		<section class="overflow-x-auto border rounded">
			<table class="min-w-full text-sm">
				<thead class="bg-gray-50 text-left">
					<tr>
						<th class="p-2">ID</th>
						<th class="p-2">Key</th>
						<th class="p-2">Customer</th>
						<th class="p-2">State</th>
						<th class="p-2">Seats</th>
						<th class="p-2">Expires</th>
						<th class="p-2">Actions</th>
					</tr>
				</thead>
				<tbody>
					{#if !loading && licenses.length === 0}
						<tr>
							<td class="p-4 text-center text-gray-500" colspan="7">No software licenses found.</td>
						</tr>
					{/if}
					{#each licenses as lic (lic.id)}
						<tr class="border-t">
							<td class="p-2">#{lic.id}</td>
							<td class="p-2 font-mono">{lic.maskedKey}</td>
							<td class="p-2">{lic.customerEmail}</td>
							<td class="p-2">{lic.state}</td>
							<td class="p-2">{lic.activeSeatsCount} / {lic.maxSeats ?? '∞'}</td>
							<td class="p-2">{lic.expiresAt ? lic.expiresAt.slice(0, 10) : 'Perpetual'}</td>
							<td class="p-2 space-x-1">
								{#if lic.state === 'active' || lic.state === 'grace_period'}
									<button type="button" disabled={busy} class="px-2 py-1 text-xs rounded border disabled:opacity-50" onclick={() => licenseAction(lic.id, 'suspend')}>Suspend</button>
								{/if}
								{#if lic.state === 'suspended' || lic.state === 'expired' || lic.state === 'grace_period'}
									<button type="button" disabled={busy} class="px-2 py-1 text-xs rounded border disabled:opacity-50" onclick={() => licenseAction(lic.id, 'reactivate')}>Reactivate</button>
								{/if}
								{#if lic.state !== 'revoked'}
									<button type="button" disabled={busy} class="px-2 py-1 text-xs rounded border border-red-300 text-red-700 disabled:opacity-50" onclick={() => licenseAction(lic.id, 'revoke')}>Revoke</button>
								{/if}
							</td>
						</tr>
						{#if lic.activations && lic.activations.length > 0}
							<tr class="bg-gray-50/60">
								<td class="p-2 pl-6 text-xs text-gray-700" colspan="7">
									<div class="flex flex-wrap gap-2">
										{#each lic.activations as act (act.id)}
											<span class="inline-flex items-center gap-1 bg-white border rounded px-2 py-0.5">
												<span>{act.deviceLabel || `Device #${act.id}`}</span>
												<button type="button" disabled={busy} class="text-red-600 underline disabled:opacity-50" onclick={() => deactivateSeat(lic.id, act.id)}>Deactivate</button>
											</span>
										{/each}
									</div>
								</td>
							</tr>
						{/if}
					{/each}
				</tbody>
			</table>
		</section>
	{:else if activeTab === 'policies'}
		<section class="border rounded p-4 space-y-3">
			<h2 class="font-medium">New License Policy</h2>
			<div class="flex flex-wrap gap-3 items-end">
				<label class="flex flex-col gap-1 text-xs text-gray-700">
					<span>Product ID</span>
					<input
						class="border rounded px-2 py-1 text-sm w-32"
						type="number"
						placeholder="Product ID"
						aria-label="Product ID"
						bind:value={newPolicyProductId}
					/>
				</label>
				<label class="flex flex-col gap-1 text-xs text-gray-700">
					<span>Key Prefix</span>
					<input
						class="border rounded px-2 py-1 text-sm w-28"
						type="text"
						placeholder="Prefix"
						aria-label="Key Prefix"
						bind:value={newPolicyPrefix}
					/>
				</label>
				<label class="flex flex-col gap-1 text-xs text-gray-700">
					<span>Max Seats</span>
					<input
						class="border rounded px-2 py-1 text-sm w-28"
						type="number"
						placeholder="Max seats"
						aria-label="Max Seats"
						bind:value={newPolicyMaxSeats}
					/>
				</label>
				<label class="flex flex-col gap-1 text-xs text-gray-700">
					<span>Validity Days</span>
					<input
						class="border rounded px-2 py-1 text-sm w-32"
						type="number"
						placeholder="Validity days"
						aria-label="Validity Days"
						bind:value={newPolicyValidityDays}
					/>
				</label>
				<label class="flex flex-col gap-1 text-xs text-gray-700">
					<span>Offline Lease TTL (s)</span>
					<input
						class="border rounded px-2 py-1 text-sm w-36"
						type="number"
						placeholder="Lease TTL (s)"
						aria-label="Offline Lease TTL in seconds"
						bind:value={newPolicyLeaseTtl}
					/>
				</label>
				<button
					type="button"
					disabled={busy}
					class="px-3 py-1.5 rounded bg-gray-900 text-white text-sm disabled:opacity-50"
					onclick={createPolicy}
				>
					Create Policy
				</button>
			</div>
		</section>

		<section class="overflow-x-auto border rounded">
			<table class="min-w-full text-sm">
				<thead class="bg-gray-50 text-left">
					<tr>
						<th class="p-2">ID</th>
						<th class="p-2">Product</th>
						<th class="p-2">Prefix</th>
						<th class="p-2">Max Seats</th>
						<th class="p-2">Validity</th>
						<th class="p-2">Offline Lease</th>
						<th class="p-2">Enabled</th>
						<th class="p-2">Actions</th>
					</tr>
				</thead>
				<tbody>
					{#if !loading && policies.length === 0}
						<tr>
							<td class="p-4 text-center text-gray-500" colspan="8">No license policies configured.</td>
						</tr>
					{/if}
					{#each policies as pol (pol.id)}
						<tr class="border-t">
							<td class="p-2">#{pol.id}</td>
							<td class="p-2">{pol.productId}{pol.variantId ? ` / v${pol.variantId}` : ''}</td>
							<td class="p-2 font-mono">{pol.keyPrefix}</td>
							<td class="p-2">{pol.maxSeats ?? '∞'}</td>
							<td class="p-2">{pol.validityDays !== null ? `${pol.validityDays}d` : 'Perpetual'}</td>
							<td class="p-2">{pol.offlineLeaseTtlSeconds}s</td>
							<td class="p-2">{pol.enabled ? 'Yes' : 'No'}</td>
							<td class="p-2">
								<button type="button" disabled={busy} class="px-2 py-1 text-xs rounded border border-red-300 text-red-700 disabled:opacity-50" onclick={() => deletePolicy(pol.id)}>Delete</button>
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else}
		<section class="flex justify-end">
			<button
				type="button"
				disabled={busy}
				class="px-3 py-1.5 rounded bg-gray-900 text-white text-sm disabled:opacity-50"
				onclick={rotateSigningKey}
			>
				Rotate Signing Key
			</button>
		</section>

		<section class="overflow-x-auto border rounded">
			<table class="min-w-full text-sm">
				<thead class="bg-gray-50 text-left">
					<tr>
						<th class="p-2">Key ID (kid)</th>
						<th class="p-2">Algorithm</th>
						<th class="p-2">Status</th>
						<th class="p-2">Created</th>
						<th class="p-2">Rotated</th>
					</tr>
				</thead>
				<tbody>
					{#if !loading && signingKeys.length === 0}
						<tr>
							<td class="p-4 text-center text-gray-500" colspan="5">No signing keys provisioned yet.</td>
						</tr>
					{/if}
					{#each signingKeys as key (key.kid)}
						<tr class="border-t">
							<td class="p-2 font-mono">{key.kid}</td>
							<td class="p-2">{key.alg} ({key.crv})</td>
							<td class="p-2">{key.status}</td>
							<td class="p-2">{key.createdAt}</td>
							<td class="p-2">{key.rotatedAt ?? '-'}</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{/if}
</div>
