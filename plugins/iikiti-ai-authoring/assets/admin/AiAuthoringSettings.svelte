<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	const PROVIDER_DEFAULTS: Record<string, { endpoint: string; model: string; label: string }> = {
		openai: { label: 'OpenAI', endpoint: 'https://api.openai.com/v1', model: 'gpt-4o-mini' },
		gemini: { label: 'Google Gemini', endpoint: 'https://generativelanguage.googleapis.com', model: 'gemini-2.5-flash' },
		anthropic: { label: 'Anthropic (Claude)', endpoint: 'https://api.anthropic.com', model: 'claude-sonnet-4-20250514' },
		ollama: { label: 'Ollama (Local)', endpoint: 'http://127.0.0.1:11434', model: 'llama3.1' },
	};

	let loading = $state(true);
	let saving = $state(false);
	let testing = $state(false);
	let statusMessage = $state('');
	let statusKind = $state<'info' | 'success' | 'error'>('info');

	let enabled = $state(false);
	let provider = $state('openai');
	let endpoint = $state('');
	let model = $state('');
	let apiKey = $state('');
	let clearApiKey = $state(false);
	let apiKeyConfigured = $state(false);
	let apiKeySource = $state('none');
	let timeoutSeconds = $state(45);
	let maxBlocksPerGeneration = $state(60);
	let maxTreeDepth = $state(8);
	let maxRepairAttempts = $state(1);
	let rateLimitPerMinute = $state(10);
	let includeSyncedComponents = $state(true);
	let customInstructions = $state('');

	async function loadConfig() {
		loading = true;
		statusMessage = '';
		try {
			const data = await api.request('/admin/ai-authoring/config');
			enabled = Boolean(data.enabled);
			provider = String(data.provider ?? 'openai');
			endpoint = String(data.endpoint ?? '');
			model = String(data.model ?? '');
			apiKeyConfigured = Boolean(data.apiKeyConfigured);
			apiKeySource = String(data.apiKeySource ?? 'none');
			timeoutSeconds = Number(data.timeoutSeconds ?? 45);
			maxBlocksPerGeneration = Number(data.maxBlocksPerGeneration ?? 60);
			maxTreeDepth = Number(data.maxTreeDepth ?? 8);
			maxRepairAttempts = Number(data.maxRepairAttempts ?? 1);
			rateLimitPerMinute = Number(data.rateLimitPerMinute ?? 10);
			includeSyncedComponents = Boolean(data.includeSyncedComponents ?? true);
			customInstructions = String(data.customInstructions ?? '');
			apiKey = '';
			clearApiKey = false;
		} catch (err) {
			statusKind = 'error';
			statusMessage = err instanceof Error ? err.message : 'Unable to load settings.';
		} finally {
			loading = false;
		}
	}

	async function saveConfig() {
		saving = true;
		statusMessage = '';
		try {
			const data = await api.request('/admin/ai-authoring/config', {
				method: 'PUT',
				body: JSON.stringify({
					enabled,
					provider,
					endpoint,
					model,
					apiKey: apiKey.trim() || undefined,
					clearApiKey,
					timeoutSeconds,
					maxBlocksPerGeneration,
					maxTreeDepth,
					maxRepairAttempts,
					rateLimitPerMinute,
					includeSyncedComponents,
					customInstructions,
				}),
			});
			apiKeyConfigured = Boolean(data.apiKeyConfigured);
			apiKeySource = String(data.apiKeySource ?? 'none');
			apiKey = '';
			clearApiKey = false;
			statusKind = 'success';
			statusMessage = 'AI Authoring settings saved.';
		} catch (err) {
			statusKind = 'error';
			statusMessage = err instanceof Error ? err.message : 'Save failed.';
		} finally {
			saving = false;
		}
	}

	async function testConnection() {
		testing = true;
		statusMessage = '';
		try {
			const data = await api.request('/admin/ai-authoring/test-connection', {
				method: 'POST',
			});
			if (!data?.ok) throw new Error(data?.error ?? 'Connection test failed.');
			statusKind = 'success';
			statusMessage = `Connected successfully to ${data.provider} (${data.model}).`;
		} catch (err) {
			statusKind = 'error';
			statusMessage = err instanceof Error ? err.message : 'Connection test failed.';
		} finally {
			testing = false;
		}
	}

	onMount(loadConfig);
</script>

<section class="ik-ai-admin">
	<header class="ik-ai-admin__header">
		<h1>AI Page &amp; Block Authoring</h1>
		<p>Configure opt-in natural-language layout generation. Generated trees are strictly validated and saved to drafts only.</p>
	</header>

	{#if statusMessage}
		<div class="ik-ai-admin__alert" data-kind={statusKind} role="status">{statusMessage}</div>
	{/if}

	{#if loading}
		<p>Loading configuration…</p>
	{:else}
		<form class="ik-ai-admin__form" onsubmit={(e) => { e.preventDefault(); void saveConfig(); }}>
			<label class="ik-ai-admin__toggle">
				<input type="checkbox" bind:checked={enabled} />
				<span>Enable AI Page &amp; Block Authoring</span>
			</label>

			<div class="ik-ai-admin__grid">
				<label>
					<span>Provider</span>
					<select bind:value={provider}>
						{#each Object.entries(PROVIDER_DEFAULTS) as [key, meta]}
							<option value={key}>{meta.label}</option>
						{/each}
					</select>
				</label>

				<label>
					<span>Model</span>
					<input type="text" bind:value={model} placeholder={PROVIDER_DEFAULTS[provider]?.model ?? ''} />
				</label>

				<label>
					<span>Endpoint override (optional)</span>
					<input type="url" bind:value={endpoint} placeholder={PROVIDER_DEFAULTS[provider]?.endpoint ?? ''} />
				</label>

				<label>
					<span>API Key ({apiKeyConfigured ? `configured via ${apiKeySource}` : 'not set'})</span>
					<input type="password" bind:value={apiKey} autocomplete="off" placeholder="Leave blank to keep existing key" />
				</label>
			</div>

			{#if apiKeyConfigured && apiKeySource === 'secret'}
				<label class="ik-ai-admin__toggle">
					<input type="checkbox" bind:checked={clearApiKey} />
					<span>Clear stored encrypted API key on save</span>
				</label>
			{/if}

			<h2>Guardrails</h2>
			<div class="ik-ai-admin__grid">
				<label>
					<span>Timeout (seconds, 5–120)</span>
					<input type="number" min="5" max="120" bind:value={timeoutSeconds} />
				</label>
				<label>
					<span>Max blocks per generation (5–150)</span>
					<input type="number" min="5" max="150" bind:value={maxBlocksPerGeneration} />
				</label>
				<label>
					<span>Max tree depth (2–12)</span>
					<input type="number" min="2" max="12" bind:value={maxTreeDepth} />
				</label>
				<label>
					<span>Max self-repair attempts (0–2)</span>
					<input type="number" min="0" max="2" bind:value={maxRepairAttempts} />
				</label>
				<label>
					<span>Rate limit / minute / user (1–60)</span>
					<input type="number" min="1" max="60" bind:value={rateLimitPerMinute} />
				</label>
			</div>

			<label class="ik-ai-admin__toggle">
				<input type="checkbox" bind:checked={includeSyncedComponents} />
				<span>Include site-accessible Synced Reusable Blocks in prompt catalog</span>
			</label>

			<label class="ik-ai-admin__full">
				<span>Site editorial instructions (optional, max 2000 chars)</span>
				<textarea rows="4" maxlength="2000" bind:value={customInstructions} placeholder="Tone, accessibility notes, or layout conventions…"></textarea>
			</label>

			<div class="ik-ai-admin__actions">
				<button type="submit" disabled={saving}>{saving ? 'Saving…' : 'Save Settings'}</button>
				<button type="button" disabled={testing} onclick={testConnection}>{testing ? 'Testing…' : 'Test Connection'}</button>
			</div>
		</form>
	{/if}
</section>

<style>
	.ik-ai-admin { max-width: 56rem; padding: 1.5rem; display: flex; flex-direction: column; gap: 1rem; }
	.ik-ai-admin__form { display: flex; flex-direction: column; gap: 1rem; }
	.ik-ai-admin__grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr)); gap: 1rem; }
	.ik-ai-admin__grid label, .ik-ai-admin__full { display: flex; flex-direction: column; gap: 0.35rem; font-size: 0.9rem; }
	.ik-ai-admin__toggle { display: flex; align-items: center; gap: 0.5rem; }
	.ik-ai-admin__actions { display: flex; gap: 0.75rem; }
	.ik-ai-admin__alert { padding: 0.75rem 1rem; border-radius: 0.5rem; border: 1px solid currentColor; }
</style>
