<script lang="ts">
	import { onMount } from 'svelte';

	type ApiClient = {
		get<T = unknown>(path: string): Promise<T>;
		post<T = unknown>(path: string, body?: unknown): Promise<T>;
		put<T = unknown>(path: string, body?: unknown): Promise<T>;
		delete<T = unknown>(path: string): Promise<T>;
	};

	interface AdapterInfo {
		pluginSlug: string;
		providerCode: string;
		displayName: string;
		activeOnSite: boolean;
		hasCredentials: boolean;
	}

	interface TaxConfig {
		providerCode: string;
		environment: 'sandbox' | 'production';
		enabled: boolean;
		fallbackPolicy: 'fail_closed' | 'fallback_local';
		commitTransactions: boolean;
		vatValidationEnabled: boolean;
		vatReverseChargeEnabled: boolean;
		sellerCountryCode: string | null;
		hasCredentials: boolean;
	}

	interface TaxTxRow {
		id: number;
		orderNumber: string;
		providerCode: string;
		state: string;
		totalTaxMinor: number;
		currencyCode: string;
		vatReverseCharge: boolean;
		lastError: string | null;
	}

	interface VatCacheRow {
		id: number;
		countryCode: string;
		vatNumber: string;
		valid: boolean;
		source: string;
		expiresAt: string;
	}

	let { api }: { api: ApiClient } = $props();

	let activeTab = $state<'config' | 'transactions' | 'vat'>('config');
	let adapters = $state<AdapterInfo[]>([]);
	let config = $state<TaxConfig>({
		providerCode: 'none',
		environment: 'sandbox',
		enabled: false,
		fallbackPolicy: 'fail_closed',
		commitTransactions: true,
		vatValidationEnabled: false,
		vatReverseChargeEnabled: false,
		sellerCountryCode: '',
		hasCredentials: false,
	});
	let transactions = $state<TaxTxRow[]>([]);
	let vatEntries = $state<VatCacheRow[]>([]);
	let credJson = $state('{}');
	let statusMessage = $state('');
	let errorMessage = $state('');
	let loading = $state(true);
	let busy = $state(false);

	async function loadAll() {
		loading = true;
		errorMessage = '';
		try {
			const [adaptersData, configData, txData, vatData] = await Promise.all([
				api.get<AdapterInfo[]>('/api/admin/ecommerce/tax-providers/adapters'),
				api.get<TaxConfig>('/api/admin/ecommerce/tax-providers/config'),
				api.get<TaxTxRow[]>('/api/admin/ecommerce/tax-providers/transactions'),
				api.get<VatCacheRow[]>('/api/admin/ecommerce/tax-providers/vat-validations'),
			]);
			adapters = adaptersData;
			config = configData;
			transactions = txData;
			vatEntries = vatData;
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to load tax provider settings.';
		} finally {
			loading = false;
		}
	}

	async function saveConfig() {
		busy = true;
		statusMessage = '';
		errorMessage = '';
		try {
			config = await api.put<TaxConfig>('/api/admin/ecommerce/tax-providers/config', config);
			statusMessage = 'Configuration saved.';
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to save configuration.';
		} finally {
			busy = false;
		}
	}

	async function saveCredentials() {
		if ('none' === config.providerCode) {
			errorMessage = 'Select a provider before saving credentials.';
			return;
		}
		busy = true;
		statusMessage = '';
		errorMessage = '';
		try {
			const parsed = JSON.parse(credJson);
			await api.put('/api/admin/ecommerce/tax-providers/credentials', {
				providerCode: config.providerCode,
				credentials: parsed,
			});
			credJson = '{}';
			statusMessage = 'Encrypted credentials saved.';
			await loadAll();
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Invalid JSON or failed to save credentials.';
		} finally {
			busy = false;
		}
	}

	async function testConnection() {
		busy = true;
		statusMessage = '';
		errorMessage = '';
		try {
			const data = await api.post<{ ok: boolean; message: string }>('/api/admin/ecommerce/tax-providers/test-connection');
			if (data.ok) {
				statusMessage = data.message;
			} else {
				errorMessage = data.message;
			}
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Connection test failed.';
		} finally {
			busy = false;
		}
	}

	async function retryCommit(id: number) {
		busy = true;
		try {
			await api.post(`/api/admin/ecommerce/tax-providers/transactions/${id}/retry-commit`);
			statusMessage = `Re-queued tax commit #${id}.`;
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Retry failed.';
		} finally {
			busy = false;
		}
	}

	async function voidTx(id: number) {
		if (!confirm(`Void tax transaction #${id}?`)) return;
		busy = true;
		try {
			await api.post(`/api/admin/ecommerce/tax-providers/transactions/${id}/void`);
			statusMessage = `Queued void for tax transaction #${id}.`;
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Void failed.';
		} finally {
			busy = false;
		}
	}

	async function deleteVat(id: number) {
		busy = true;
		try {
			await api.delete(`/api/admin/ecommerce/tax-providers/vat-validations/${id}`);
			vatEntries = vatEntries.filter((v) => v.id !== id);
			statusMessage = 'Deleted VAT cache entry.';
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Delete failed.';
		} finally {
			busy = false;
		}
	}

	onMount(loadAll);
</script>

<div class="p-6 space-y-6">
	<div class="flex items-center justify-between">
		<h1 class="text-2xl font-semibold">Live Tax Providers &amp; EU/UK VAT Validation</h1>
		<a href="#/pipelines" class="text-sm underline">Automate in Visual Pipelines →</a>
	</div>

	{#if statusMessage}
		<div class="p-3 rounded border border-green-300 bg-green-50 text-sm" role="status">{statusMessage}</div>
	{/if}
	{#if errorMessage}
		<div class="p-3 rounded border border-red-300 bg-red-50 text-sm" role="alert">{errorMessage}</div>
	{/if}

	<div class="flex gap-2 border-b pb-2" role="tablist">
		<button type="button" role="tab" aria-selected={activeTab === 'config'} onclick={() => (activeTab = 'config')} class="px-3 py-1.5 text-sm rounded {activeTab === 'config' ? 'bg-black text-white' : 'border'}">Configuration</button>
		<button type="button" role="tab" aria-selected={activeTab === 'transactions'} onclick={() => (activeTab = 'transactions')} class="px-3 py-1.5 text-sm rounded {activeTab === 'transactions' ? 'bg-black text-white' : 'border'}">Transactions ({transactions.length})</button>
		<button type="button" role="tab" aria-selected={activeTab === 'vat'} onclick={() => (activeTab = 'vat')} class="px-3 py-1.5 text-sm rounded {activeTab === 'vat' ? 'bg-black text-white' : 'border'}">VAT Cache ({vatEntries.length})</button>
	</div>

	{#if loading}
		<p class="text-sm text-gray-500">Loading tax provider settings...</p>
	{:else if activeTab === 'config'}
		<div class="grid gap-4 max-w-2xl">
			<label class="block">
				<span class="text-sm font-medium">Active Provider</span>
				<select bind:value={config.providerCode} class="mt-1 block w-full border rounded p-2">
					<option value="none">None (use local jurisdiction rates)</option>
					{#each adapters as adapter (adapter.providerCode)}
						<option value={adapter.providerCode} disabled={!adapter.activeOnSite}>
							{adapter.displayName} {adapter.activeOnSite ? '' : '(plugin inactive)'}
						</option>
					{/each}
				</select>
			</label>
			<label class="block">
				<span class="text-sm font-medium">Environment</span>
				<select bind:value={config.environment} class="mt-1 block w-full border rounded p-2">
					<option value="sandbox">Sandbox</option>
					<option value="production">Production</option>
				</select>
			</label>
			<label class="flex items-center gap-2 text-sm">
				<input type="checkbox" bind:checked={config.enabled} />
				Enable live tax calculation
			</label>
			<label class="block">
				<span class="text-sm font-medium">Fallback Policy on Outage</span>
				<select bind:value={config.fallbackPolicy} class="mt-1 block w-full border rounded p-2">
					<option value="fail_closed">Fail closed (return HTTP 503 at checkout)</option>
					<option value="fallback_local">Fall back to local jurisdiction rates</option>
				</select>
			</label>
			<label class="flex items-center gap-2 text-sm">
				<input type="checkbox" bind:checked={config.commitTransactions} />
				Async commit / void / refund tax transactions on order events
			</label>
			<label class="flex items-center gap-2 text-sm">
				<input type="checkbox" bind:checked={config.vatValidationEnabled} />
				Enable EU VIES / UK HMRC VAT ID validation
			</label>
			<label class="flex items-center gap-2 text-sm">
				<input type="checkbox" bind:checked={config.vatReverseChargeEnabled} />
				Apply cross-border B2B VAT reverse charge (0%)
			</label>
			<label class="block">
				<span class="text-sm font-medium">Seller Country Code (ISO-2)</span>
				<input type="text" maxlength="2" bind:value={config.sellerCountryCode} class="mt-1 block w-32 border rounded p-2 uppercase" />
			</label>
			<div class="flex gap-3">
				<button type="button" disabled={busy} onclick={saveConfig} class="px-4 py-2 rounded bg-black text-white text-sm">Save Configuration</button>
				<button type="button" disabled={busy} onclick={testConnection} class="px-4 py-2 rounded border text-sm">Test Connection</button>
			</div>
			<hr />
			<div class="space-y-2">
				<h2 class="font-medium text-sm">Encrypted Provider Credentials ({config.hasCredentials ? 'Configured' : 'Not configured'})</h2>
				<textarea bind:value={credJson} rows="4" aria-label="Provider Credentials JSON" class="w-full border rounded p-2 font-mono text-xs"></textarea>
				<button type="button" disabled={busy} onclick={saveCredentials} class="px-4 py-2 rounded border text-sm">Save Credentials</button>
			</div>
		</div>
	{:else if activeTab === 'transactions'}
		<table class="w-full text-sm border">
			<thead>
				<tr class="text-left border-b">
					<th class="p-2">Order</th>
					<th class="p-2">Provider</th>
					<th class="p-2">State</th>
					<th class="p-2">Tax (Minor)</th>
					<th class="p-2">Actions</th>
				</tr>
			</thead>
			<tbody>
				{#each transactions as tx (tx.id)}
					<tr class="border-b">
						<td class="p-2">{tx.orderNumber}</td>
						<td class="p-2">{tx.providerCode}</td>
						<td class="p-2">{tx.state}</td>
						<td class="p-2">{tx.totalTaxMinor} {tx.currencyCode}</td>
						<td class="p-2 flex gap-2">
							<button type="button" disabled={busy} onclick={() => retryCommit(tx.id)} class="px-2 py-1 border rounded text-xs">Retry</button>
							<button type="button" disabled={busy} onclick={() => voidTx(tx.id)} class="px-2 py-1 border rounded text-xs">Void</button>
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{:else}
		<table class="w-full text-sm border">
			<thead>
				<tr class="text-left border-b">
					<th class="p-2">Country</th>
					<th class="p-2">VAT Number</th>
					<th class="p-2">Valid</th>
					<th class="p-2">Source</th>
					<th class="p-2">Actions</th>
				</tr>
			</thead>
			<tbody>
				{#each vatEntries as entry (entry.id)}
					<tr class="border-b">
						<td class="p-2">{entry.countryCode}</td>
						<td class="p-2">{entry.vatNumber}</td>
						<td class="p-2">{entry.valid ? 'Yes' : 'No'}</td>
						<td class="p-2">{entry.source}</td>
						<td class="p-2">
							<button type="button" disabled={busy} onclick={() => deleteVat(entry.id)} class="px-2 py-1 border rounded text-xs">Delete</button>
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{/if}
</div>
