<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	let loading = $state(true);
	let saving = $state(false);
	let testing = $state(false);
	let error = $state('');
	let message = $state('');
	let testResult = $state<Record<string, unknown> | null>(null);
	let diagnostics = $state<{ tesseractAvailable: boolean; pdftoppmAvailable: boolean; pendingProposals: number }>({
		tesseractAvailable: false,
		pdftoppmAvailable: false,
		pendingProposals: 0,
	});

	let enabled = $state(false);
	let provider = $state('openai');
	let endpoint = $state('');
	let model = $state('');
	let apiKey = $state('');
	let clearApiKey = $state(false);
	let hasApiKey = $state(false);
	let apiKeySource = $state('none');
	let timeoutSeconds = $state(30);
	let ocrMode = $state('local_tesseract');
	let tesseractLanguages = $state('eng');
	let ocrMaxPages = $state(10);
	let scannedPdfMinChars = $state(80);
	let ocrImagesEnabled = $state(true);
	let maxOcrBytes = $state(500000);
	let localeOverridesText = $state('');
	let maxLocalesPerRun = $state(10);
	let tagNamespace = $state('asset');
	let maxTagsPerAsset = $state(8);
	let enrichPrivateAssets = $state(false);
	let allowLocalOcrOnPrivateAssets = $state(true);
	let reviewerRoleKey = $state('ROLE_SITE_MANAGER');
	let requireReviewBeforePublish = $state(false);

	const DEFAULT_MODELS: Record<string, string> = {
		openai: 'gpt-4o-mini',
		gemini: 'gemini-2.5-flash',
		ollama: 'llava',
	};

	function handleProviderChange(nextProvider: string): void {
		const isEmptyOrDefault = model.trim() === '' || Object.values(DEFAULT_MODELS).includes(model.trim());
		provider = nextProvider;
		if (isEmptyOrDefault) {
			model = DEFAULT_MODELS[nextProvider] ?? '';
		}
	}

	async function load(): Promise<void> {
		loading = true;
		error = '';
		try {
			const res = await api.request('/admin/plugins/iikiti-dam-enrichment/config');
			const cfg = res.config ?? {};
			diagnostics = res.diagnostics ?? diagnostics;
			enabled = Boolean(cfg.enabled);
			provider = String(cfg.provider ?? 'openai');
			endpoint = String(cfg.endpoint ?? '');
			model = String(cfg.model ?? '');
			hasApiKey = Boolean(cfg.hasApiKey);
			apiKeySource = String(cfg.apiKeySource ?? 'none');
			timeoutSeconds = Number(cfg.timeoutSeconds ?? 30);
			ocrMode = String(cfg.ocrMode ?? 'local_tesseract');
			tesseractLanguages = String(cfg.tesseractLanguages ?? 'eng');
			ocrMaxPages = Number(cfg.ocrMaxPages ?? 10);
			scannedPdfMinChars = Number(cfg.scannedPdfMinChars ?? 80);
			ocrImagesEnabled = Boolean(cfg.ocrImagesEnabled ?? true);
			maxOcrBytes = Number(cfg.maxOcrBytes ?? 500000);
			localeOverridesText = Array.isArray(cfg.localeOverrides) ? cfg.localeOverrides.join(', ') : '';
			maxLocalesPerRun = Number(cfg.maxLocalesPerRun ?? 10);
			tagNamespace = String(cfg.tagNamespace ?? 'asset');
			maxTagsPerAsset = Number(cfg.maxTagsPerAsset ?? 8);
			enrichPrivateAssets = Boolean(cfg.enrichPrivateAssets);
			allowLocalOcrOnPrivateAssets = Boolean(cfg.allowLocalOcrOnPrivateAssets ?? true);
			reviewerRoleKey = String(cfg.reviewerRoleKey ?? 'ROLE_SITE_MANAGER');
			requireReviewBeforePublish = Boolean(cfg.requireReviewBeforePublish);
			apiKey = '';
			clearApiKey = false;
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to load AI DAM Enrichment settings.';
		} finally {
			loading = false;
		}
	}

	async function save(): Promise<void> {
		saving = true;
		error = '';
		message = '';
		try {
			const localeOverrides = localeOverridesText
				.split(',')
				.map((s) => s.trim())
				.filter((s) => s.length > 0);
			const payload: Record<string, unknown> = {
				enabled,
				provider,
				endpoint,
				model,
				timeoutSeconds,
				ocrMode,
				tesseractLanguages,
				ocrMaxPages,
				scannedPdfMinChars,
				ocrImagesEnabled,
				maxOcrBytes,
				localeOverrides,
				maxLocalesPerRun,
				tagNamespace,
				maxTagsPerAsset,
				enrichPrivateAssets,
				allowLocalOcrOnPrivateAssets,
				reviewerRoleKey,
				requireReviewBeforePublish,
				clearApiKey,
			};
			if (apiKey.trim().length > 0) {
				payload.apiKey = apiKey.trim();
			}
			await api.request('/admin/plugins/iikiti-dam-enrichment/config', {
				method: 'PUT',
				body: JSON.stringify(payload),
			});
			message = 'Settings saved.';
			await load();
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to save settings.';
		} finally {
			saving = false;
		}
	}

	async function testConnection(): Promise<void> {
		testing = true;
		error = '';
		testResult = null;
		try {
			testResult = await api.request('/admin/plugins/iikiti-dam-enrichment/test', {
				method: 'POST',
				body: '{}',
			});
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Connection test failed.';
		} finally {
			testing = false;
		}
	}

	onMount(() => {
		void load();
	});
</script>

<section class="space-y-6 p-6">
	<header class="flex flex-wrap items-end justify-between gap-4">
		<div>
			<p class="text-xs uppercase tracking-[0.24em] text-text-muted">Digital Asset Manager</p>
			<h1 class="mt-1 text-2xl font-semibold text-text">AI DAM Enrichment</h1>
			<p class="mt-1 text-sm text-text-muted">Generate localized WCAG 2.2 alt text, descriptions, tags, and hybrid OCR with human review via the Workflow Task Inbox.</p>
		</div>
		<div class="flex gap-2">
			<button type="button" class="iikiti-btn iikiti-btn--secondary" disabled={testing || loading} onclick={() => void testConnection()}>
				{testing ? 'Testing…' : 'Test Connection & OCR'}
			</button>
			<button type="button" class="iikiti-btn iikiti-btn--primary" disabled={saving || loading} onclick={() => void save()}>
				{saving ? 'Saving…' : 'Save Settings'}
			</button>
		</div>
	</header>

	{#if error}<div role="alert" aria-live="assertive" class="rounded border border-danger/30 bg-danger/5 px-4 py-3 text-sm text-danger">{error}</div>{/if}
	{#if message}<div role="status" aria-live="polite" class="rounded border border-success/30 bg-success/5 px-4 py-3 text-sm text-success">{message}</div>{/if}
	{#if testResult}
		<div class="rounded border border-border bg-surface px-4 py-3 text-sm">
			<strong>Test Result:</strong> {testResult.ok ? 'Connected' : String(testResult.error ?? 'Failed')}
			· tesseract: {testResult.tesseractAvailable ? 'available' : 'missing'}
			· pdftoppm: {testResult.pdftoppmAvailable ? 'available' : 'missing'}
		</div>
	{/if}

	<div class="grid gap-4 sm:grid-cols-3">
		<div class="rounded-lg border border-border bg-surface p-4 text-sm">
			<div class="text-xs text-text-muted">Tesseract OCR</div>
			<div class="mt-1 font-semibold">{diagnostics.tesseractAvailable ? 'Available' : 'Not found'}</div>
		</div>
		<div class="rounded-lg border border-border bg-surface p-4 text-sm">
			<div class="text-xs text-text-muted">Poppler (pdftoppm)</div>
			<div class="mt-1 font-semibold">{diagnostics.pdftoppmAvailable ? 'Available' : 'Not found'}</div>
		</div>
		<div class="rounded-lg border border-border bg-surface p-4 text-sm">
			<div class="text-xs text-text-muted">Pending Inbox Reviews</div>
			<div class="mt-1 font-semibold">{diagnostics.pendingProposals}</div>
		</div>
	</div>

	{#if loading}
		<p class="text-sm text-text-muted">Loading configuration…</p>
	{:else}
		<div class="grid gap-6 lg:grid-cols-2">
			<div class="space-y-4 rounded-lg border border-border bg-surface p-5">
				<h2 class="text-base font-semibold text-text">AI Provider</h2>
				<label class="flex items-center gap-2 text-sm">
					<input type="checkbox" bind:checked={enabled} />
					<span>Enable AI DAM enrichment processor</span>
				</label>
				<label class="block text-xs text-text-muted">
					Provider
					<select class="admin-input mt-1 w-full" value={provider} onchange={(e) => handleProviderChange(e.currentTarget.value)}>
						<option value="openai">OpenAI / OpenAI-compatible</option>
						<option value="gemini">Google Gemini</option>
						<option value="ollama">Ollama (Local/LAN)</option>
					</select>
				</label>
				<label class="block text-xs text-text-muted">
					Model
					<input class="admin-input mt-1 w-full" type="text" bind:value={model} placeholder="gpt-4o-mini / gemini-2.5-flash / llava" />
				</label>
				<label class="block text-xs text-text-muted">
					Custom Endpoint (optional)
					<input class="admin-input mt-1 w-full" type="url" bind:value={endpoint} placeholder="https://api.openai.com/v1" />
				</label>
				<label class="block text-xs text-text-muted">
					API Key ({hasApiKey ? `configured via ${apiKeySource}` : 'not set'})
					<input class="admin-input mt-1 w-full" type="password" bind:value={apiKey} oninput={() => { if (apiKey.trim().length > 0) clearApiKey = false; }} placeholder="Leave blank to keep existing key" autocomplete="off" />
				</label>
				{#if hasApiKey}
					<label class="flex items-center gap-2 text-xs text-text-muted">
						<input type="checkbox" bind:checked={clearApiKey} />
						<span>Clear stored API key</span>
					</label>
				{/if}
				<label class="block text-xs text-text-muted">
					Request Timeout (seconds)
					<input class="admin-input mt-1 w-full" type="number" min="5" max="120" bind:value={timeoutSeconds} />
				</label>
			</div>

			<div class="space-y-4 rounded-lg border border-border bg-surface p-5">
				<h2 class="text-base font-semibold text-text">Hybrid OCR, Locales &amp; Review Gate</h2>
				<label class="block text-xs text-text-muted">
					OCR Mode
					<select class="admin-input mt-1 w-full" bind:value={ocrMode}>
						<option value="local_tesseract">Hybrid: Local Tesseract (pdftoppm + tesseract)</option>
						<option value="vision_llm">Vision LLM OCR</option>
						<option value="disabled">Disabled</option>
					</select>
				</label>
				<div class="grid gap-3 sm:grid-cols-2">
					<label class="block text-xs text-text-muted">
						Tesseract Languages
						<input class="admin-input mt-1 w-full" type="text" bind:value={tesseractLanguages} placeholder="eng" />
					</label>
					<label class="block text-xs text-text-muted">
						Max OCR Pages (PDF)
						<input class="admin-input mt-1 w-full" type="number" min="1" max="50" bind:value={ocrMaxPages} />
					</label>
				</div>
				<label class="flex items-center gap-2 text-sm">
					<input type="checkbox" bind:checked={ocrImagesEnabled} />
					<span>Run OCR on raster images</span>
				</label>
				<label class="block text-xs text-text-muted">
					Target Locale Overrides (comma-separated BCP 47, blank = auto from Sites/App)
					<input class="admin-input mt-1 w-full" type="text" bind:value={localeOverridesText} placeholder="en, fr-CA" />
				</label>
				<div class="grid gap-3 sm:grid-cols-2">
					<label class="block text-xs text-text-muted">
						Tag Namespace
						<input class="admin-input mt-1 w-full" type="text" bind:value={tagNamespace} />
					</label>
					<label class="block text-xs text-text-muted">
						Reviewer Role Key
						<input class="admin-input mt-1 w-full" type="text" bind:value={reviewerRoleKey} />
					</label>
				</div>
				<label class="flex items-center gap-2 text-sm">
					<input type="checkbox" bind:checked={requireReviewBeforePublish} />
					<span>Require Workflow Task Inbox approval before publishing (<code>visibility = public</code>)</span>
				</label>
				<label class="flex items-center gap-2 text-sm">
					<input type="checkbox" bind:checked={enrichPrivateAssets} />
					<span>Allow sending private/expired assets to external AI endpoints</span>
				</label>
				<label class="flex items-center gap-2 text-sm">
					<input type="checkbox" bind:checked={allowLocalOcrOnPrivateAssets} />
					<span>Allow local Tesseract OCR on private assets</span>
				</label>
			</div>
		</div>
	{/if}
</section>
