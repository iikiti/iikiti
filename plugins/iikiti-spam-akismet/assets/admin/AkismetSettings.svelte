<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	type AkismetConfig = {
		enabled: boolean;
		blogUrl: string | null;
		failMode: 'open' | 'closed';
		sendFeedback: boolean;
		firewallStrikeOnFail: boolean;
		testMode: boolean;
		hasApiKey: boolean;
		lastVerifiedAt: string | null;
	};

	let enabled = $state(false);
	let blogUrl = $state('');
	let failMode = $state<'open' | 'closed'>('open');
	let sendFeedback = $state(true);
	let firewallStrikeOnFail = $state(true);
	let testMode = $state(false);
	let hasApiKey = $state(false);
	let lastVerifiedAt = $state<string | null>(null);
	let apiKeyInput = $state('');
	let saving = $state(false);
	let verifying = $state(false);
	let statusMessage = $state('');
	let errorMessage = $state('');

	function applyConfig(cfg: Partial<AkismetConfig>): void {
		enabled = Boolean(cfg.enabled);
		blogUrl = cfg.blogUrl ?? '';
		failMode = cfg.failMode === 'closed' ? 'closed' : 'open';
		sendFeedback = cfg.sendFeedback !== false;
		firewallStrikeOnFail = cfg.firewallStrikeOnFail !== false;
		testMode = Boolean(cfg.testMode);
		hasApiKey = Boolean(cfg.hasApiKey);
		lastVerifiedAt = cfg.lastVerifiedAt ?? null;
	}

	async function loadConfig(): Promise<void> {
		errorMessage = '';
		try {
			const data = await api.get<{ config?: Partial<AkismetConfig> }>('/api/admin/plugins/iikiti-spam-akismet/config');
			applyConfig(data.config ?? {});
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Unable to load Akismet configuration.';
		}
	}

	async function saveConfig(clearApiKey = false): Promise<void> {
		saving = true;
		errorMessage = '';
		statusMessage = '';
		try {
			const body: Record<string, unknown> = {
				enabled,
				blogUrl: blogUrl.trim() || null,
				failMode,
				sendFeedback,
				firewallStrikeOnFail,
				testMode,
			};
			if (clearApiKey) {
				body.clearApiKey = true;
			} else if (apiKeyInput.trim()) {
				body.apiKey = apiKeyInput.trim();
			}
			const data = await api.put<{ config?: Partial<AkismetConfig> }>('/api/admin/plugins/iikiti-spam-akismet/config', body);
			applyConfig(data.config ?? {});
			apiKeyInput = '';
			statusMessage = clearApiKey ? 'Akismet API key cleared.' : 'Akismet configuration saved.';
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to save Akismet configuration.';
		} finally {
			saving = false;
		}
	}

	async function verifyKey(): Promise<void> {
		verifying = true;
		errorMessage = '';
		statusMessage = '';
		try {
			const data = await api.post<{ valid?: boolean; debugHelp?: string | null; lastVerifiedAt?: string | null }>(
				'/api/admin/plugins/iikiti-spam-akismet/verify',
				{
					apiKey: apiKeyInput.trim() || undefined,
					blogUrl: blogUrl.trim() || undefined,
				},
			);
			if (data.valid) {
				if (data.lastVerifiedAt !== undefined) {
					lastVerifiedAt = data.lastVerifiedAt;
				}
				statusMessage = 'Akismet API key verified successfully.';
			} else {
				errorMessage = data.debugHelp ? `Invalid Akismet API key: ${data.debugHelp}` : 'Akismet API key is invalid.';
			}
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to verify Akismet API key.';
		} finally {
			verifying = false;
		}
	}

	onMount(() => {
		void loadConfig();
	});
</script>

<section class="iikiti-akismet-settings" aria-label="Akismet Spam Protection Settings">
	<h1>Akismet Spam Protection</h1>

	{#if statusMessage}
		<p role="status">{statusMessage}</p>
	{/if}
	{#if errorMessage}
		<p role="alert">{errorMessage}</p>
	{/if}

	<label>
		<input type="checkbox" bind:checked={enabled} />
		Enable Akismet spam checking for this site
	</label>

	<div>
		<label>
			Akismet API Key ({hasApiKey ? 'Configured' : 'Not configured'})
			<input type="password" bind:value={apiKeyInput} placeholder={hasApiKey ? 'Enter new key to replace' : 'Enter Akismet API key'} autocomplete="off" />
		</label>
		{#if hasApiKey}
			<button type="button" disabled={saving} onclick={() => saveConfig(true)}>Clear API Key</button>
		{/if}
		<button type="button" disabled={verifying} onclick={verifyKey}>
			{verifying ? 'Verifying...' : 'Verify API Key'}
		</button>
		{#if lastVerifiedAt}
			<small>Last verified: {lastVerifiedAt}</small>
		{/if}
	</div>

	<label>
		Site / Blog URL (optional override)
		<input type="url" bind:value={blogUrl} placeholder="https://example.com" />
	</label>

	<label>
		Upstream failure mode
		<select bind:value={failMode}>
			<option value="open">Fail Open (allow submissions if Akismet is unreachable)</option>
			<option value="closed">Fail Closed (return 503 if Akismet is unreachable)</option>
		</select>
	</label>

	<label>
		<input type="checkbox" bind:checked={sendFeedback} />
		Send spam/ham feedback when admins mark or unmark submissions as spam
	</label>

	<label>
		<input type="checkbox" bind:checked={firewallStrikeOnFail} />
		Record security firewall strike on Akismet spam match
	</label>

	<label>
		<input type="checkbox" bind:checked={testMode} />
		Test mode (sends <code>is_test=1</code> to Akismet)
	</label>

	<button type="button" disabled={saving} onclick={() => saveConfig(false)}>
		{saving ? 'Saving...' : 'Save Settings'}
	</button>
</section>
