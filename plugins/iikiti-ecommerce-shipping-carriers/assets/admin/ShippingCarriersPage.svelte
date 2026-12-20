<script lang="ts">
	import { onMount } from 'svelte';

	type ApiClient = {
		get<T = unknown>(path: string): Promise<T>;
		post<T = unknown>(path: string, body?: unknown): Promise<T>;
		put<T = unknown>(path: string, body?: unknown): Promise<T>;
	};

	interface CarrierAdapter {
		pluginSlug: string;
		carrierCode: string;
		displayName: string;
		activeOnSite: boolean;
		hasCredentials: boolean;
		capabilities: {
			liveRates: boolean;
			labels: boolean;
			voidLabel: boolean;
			webhooks: boolean;
			trackingPoll: boolean;
		};
	}

	interface CarrierConfig {
		carrierCode: string;
		enabled: boolean;
		environment: 'sandbox' | 'production';
		fallbackPolicy: 'graceful_fallback' | 'fail_closed';
		defaultLabelFormat: 'pdf' | 'zpl' | 'png';
		rateMarkupMinor: number;
		rateMarkupBps: number;
		labelRetentionDays: number;
		hasCredentials: boolean;
	}

	let { api }: { api: ApiClient } = $props();

	let adapters = $state<CarrierAdapter[]>([]);
	let selectedCarrier = $state<string | null>(null);
	let config = $state<CarrierConfig | null>(null);
	let credJson = $state('{}');
	let webhookSecret = $state('');
	let statusMessage = $state('');
	let errorMessage = $state('');
	let loading = $state(true);
	let busy = $state(false);

	async function loadAdapters() {
		loading = true;
		errorMessage = '';
		try {
			adapters = await api.get<CarrierAdapter[]>('/api/admin/ecommerce/shipping-carriers/adapters');
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to load carrier adapters.';
		} finally {
			loading = false;
		}
	}

	async function selectCarrier(code: string) {
		selectedCarrier = code;
		statusMessage = '';
		errorMessage = '';
		try {
			config = await api.get<CarrierConfig>(`/api/admin/ecommerce/shipping-carriers/${code}/config`);
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to load carrier config.';
		}
	}

	async function saveConfig() {
		if (!config) return;
		busy = true;
		statusMessage = '';
		errorMessage = '';
		try {
			config = await api.put<CarrierConfig>(`/api/admin/ecommerce/shipping-carriers/${config.carrierCode}/config`, config);
			statusMessage = `Saved ${config.carrierCode} configuration.`;
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to save configuration.';
		} finally {
			busy = false;
		}
	}

	async function saveCredentials() {
		if (!selectedCarrier) return;
		busy = true;
		statusMessage = '';
		errorMessage = '';
		try {
			const parsed = JSON.parse(credJson);
			await api.put(`/api/admin/ecommerce/shipping-carriers/${selectedCarrier}/credentials`, { credentials: parsed });
			credJson = '{}';
			statusMessage = `Saved encrypted credentials for ${selectedCarrier}.`;
			await loadAdapters();
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Invalid JSON or save failed.';
		} finally {
			busy = false;
		}
	}

	async function saveWebhookSecret() {
		if (!selectedCarrier || !webhookSecret.trim()) return;
		busy = true;
		try {
			await api.put(`/api/admin/ecommerce/shipping-carriers/${selectedCarrier}/webhook-secret`, { secret: webhookSecret.trim() });
			webhookSecret = '';
			statusMessage = `Saved webhook secret for ${selectedCarrier}.`;
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to save webhook secret.';
		} finally {
			busy = false;
		}
	}

	async function testConnection() {
		if (!selectedCarrier) return;
		busy = true;
		try {
			const data = await api.post<{ ok: boolean; message: string }>(`/api/admin/ecommerce/shipping-carriers/${selectedCarrier}/test-connection`);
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

	onMount(loadAdapters);
</script>

<div class="p-6 space-y-6">
	<div class="flex items-center justify-between">
		<h1 class="text-2xl font-semibold">Live Shipping Carriers</h1>
		<a href="#/pipelines" class="text-sm underline">Automate in Visual Pipelines →</a>
	</div>

	{#if statusMessage}
		<div class="p-3 rounded border border-green-300 bg-green-50 text-sm" role="status">{statusMessage}</div>
	{/if}
	{#if errorMessage}
		<div class="p-3 rounded border border-red-300 bg-red-50 text-sm" role="alert">{errorMessage}</div>
	{/if}

	{#if loading}
		<p class="text-sm text-gray-500">Loading carrier adapters...</p>
	{:else}
		<div class="grid gap-4 md:grid-cols-3">
			{#each adapters as adapter (adapter.carrierCode)}
				<button type="button" onclick={() => selectCarrier(adapter.carrierCode)} class="text-left border rounded p-4 space-y-1 {selectedCarrier === adapter.carrierCode ? 'border-black' : ''}">
					<div class="flex items-center justify-between">
						<span class="font-medium">{adapter.displayName}</span>
						<span class="text-xs px-2 py-0.5 rounded border">{adapter.activeOnSite ? 'Active' : 'Inactive'}</span>
					</div>
					<p class="text-xs text-gray-500">{adapter.pluginSlug}</p>
					<p class="text-xs">Credentials: {adapter.hasCredentials ? 'Configured' : 'Not configured'}</p>
				</button>
			{/each}
		</div>

		{#if config}
			<div class="border rounded p-4 space-y-4 max-w-2xl">
				<h2 class="text-lg font-medium">Configure {config.carrierCode}</h2>
				<label class="flex items-center gap-2 text-sm">
					<input type="checkbox" bind:checked={config.enabled} />
					Enable carrier
				</label>
				<div class="grid gap-3 md:grid-cols-2">
					<label class="block text-sm">
						Environment
						<select bind:value={config.environment} class="mt-1 block w-full border rounded p-2">
							<option value="sandbox">Sandbox</option>
							<option value="production">Production</option>
						</select>
					</label>
					<label class="block text-sm">
						Fallback Policy
						<select bind:value={config.fallbackPolicy} class="mt-1 block w-full border rounded p-2">
							<option value="graceful_fallback">Graceful fallback</option>
							<option value="fail_closed">Fail closed (HTTP 503)</option>
						</select>
					</label>
					<label class="block text-sm">
						Default Label Format
						<select bind:value={config.defaultLabelFormat} class="mt-1 block w-full border rounded p-2">
							<option value="pdf">PDF</option>
							<option value="zpl">ZPL</option>
							<option value="png">PNG</option>
						</select>
					</label>
					<label class="block text-sm">
						Label Retention (days)
						<input type="number" min="1" max="3650" bind:value={config.labelRetentionDays} class="mt-1 block w-full border rounded p-2" />
					</label>
				</div>
				<div class="flex gap-3">
					<button type="button" disabled={busy} onclick={saveConfig} class="px-4 py-2 rounded bg-black text-white text-sm">Save Config</button>
					<button type="button" disabled={busy} onclick={testConnection} class="px-4 py-2 rounded border text-sm">Test Connection</button>
				</div>
				<hr />
				<div class="space-y-2">
					<label class="block text-sm font-medium">
						Encrypted Credentials JSON
						<textarea bind:value={credJson} rows="3" class="mt-1 w-full border rounded p-2 font-mono text-xs"></textarea>
					</label>
					<button type="button" disabled={busy} onclick={saveCredentials} class="px-3 py-1.5 rounded border text-sm">Save Credentials</button>
				</div>
				<div class="space-y-2">
					<label class="block text-sm font-medium">
						Webhook Signing Secret
						<input type="password" bind:value={webhookSecret} class="mt-1 w-full border rounded p-2 text-sm" />
					</label>
					<button type="button" disabled={busy} onclick={saveWebhookSecret} class="px-3 py-1.5 rounded border text-sm">Save Webhook Secret</button>
				</div>
			</div>
		{/if}
	{/if}
</div>
