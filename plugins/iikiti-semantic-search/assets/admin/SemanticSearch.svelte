<script lang="ts">
	import { onDestroy, onMount } from 'svelte';
	import { Badge, LoadingState, ModalDialog, PageHeader } from '@iikiti/ui';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	interface ProviderInfo {
		name: string;
		label: string;
		requiresApiKey: boolean;
		supportsVisionCaptioning: boolean;
	}

	interface PgvectorStatus {
		available: boolean;
		installed: boolean;
		availableVersion: string | null;
		installedVersion: string | null;
		schemaReady: boolean;
		halfvecSupported: boolean;
		iterativeScanSupported: boolean;
		message: string;
	}

	interface IndexCoverage {
		slug: string;
		name: string;
		engine: string;
		systemLocked: boolean;
		hybridEnabled: boolean;
		coverage: {
			indexedObjects: number;
			embeddedObjects: number;
			chunkCount: number;
		};
	}

	interface SanitizedConfig {
		provider: string;
		endpoint: string;
		resolvedEndpoint: string;
		endpointAllowed: boolean;
		allowPrivateEndpoints: boolean;
		model: string;
		dimensions: number;
		hasApiKey: boolean;
		apiKeySource: 'secret' | 'env' | 'none';
		rrfK: number;
		lexicalWeight: number;
		semanticWeight: number;
		minSimilarity: number;
		queryTimeoutMs: number;
		hybridIndexSlugs: string[];
		visionCaptioningEnabled: boolean;
		visionModel: string;
		captionPrivateAssets: boolean;
		embedPrivateAssets: boolean;
		relatedContentTypes?: string[];
		configured: boolean;
	}

	interface StateResponse {
		plugin: string;
		providers: ProviderInfo[];
		pgvector: PgvectorStatus;
		indexes: IndexCoverage[];
		config: SanitizedConfig;
	}

	interface PlaygroundScoreDetails {
		rrf?: number | null;
		lexicalScore?: number | null;
		semanticScore?: number | null;
	}

	interface PlaygroundHit {
		id: number | string;
		type: string;
		rank: number;
		data: Record<string, unknown>;
		highlights?: {
			snippet?: string;
		};
		scores?: PlaygroundScoreDetails;
	}

	interface PlaygroundResponse {
		query: string;
		slug: string;
		mode: string;
		degraded: boolean;
		degradedReason?: string | null;
		total: number;
		elapsedMs: number;
		hits: PlaygroundHit[];
	}

	interface FormSnapshot {
		provider: string;
		endpoint: string;
		resolvedEndpoint: string;
		model: string;
		dimensions: number;
		rrfK: number;
		lexicalWeight: number;
		semanticWeight: number;
		minSimilarity: number;
		queryTimeoutMs: number;
		hybridIndexSlugs: string[];
		visionCaptioningEnabled: boolean;
		visionModel: string;
		captionPrivateAssets: boolean;
		embedPrivateAssets: boolean;
		relatedContentTypes: string[];
	}

	interface SnippetToken {
		text: string;
		highlight: boolean;
	}

	let { api }: Props = $props();

	const PRESETS: Record<string, { endpoint: string; model: string; dimensions: number; visionModel: string }> = {
		openai: {
			endpoint: 'https://api.openai.com/v1',
			model: 'text-embedding-3-small',
			dimensions: 1536,
			visionModel: 'gpt-4o-mini',
		},
		ollama: {
			endpoint: 'http://127.0.0.1:11434',
			model: 'nomic-embed-text',
			dimensions: 768,
			visionModel: 'llava',
		},
		gemini: {
			endpoint: 'https://generativelanguage.googleapis.com',
			model: 'gemini-embedding-001',
			dimensions: 768,
			visionModel: 'gemini-2.5-flash',
		},
	};

	const ALL_PRESET_ENDPOINTS = new Set(Object.values(PRESETS).map((preset) => preset.endpoint));

	let loading = $state(true);
	let refreshing = $state(false);
	let saving = $state(false);
	let testing = $state(false);
	let backfilling = $state(false);
	let searching = $state(false);

	let loadError: string | null = $state(null);
	let loadErrorStatus: number | null = $state(null);
	let banner: { kind: 'success' | 'warning' | 'error'; text: string } | null = $state(null);

	let providers: ProviderInfo[] = $state([]);
	let pgvector: PgvectorStatus | null = $state(null);
	let indexes: IndexCoverage[] = $state([]);
	let savedSnapshot: FormSnapshot | null = $state(null);

	let provider = $state('openai');
	let endpoint = $state('');
	let model = $state('text-embedding-3-small');
	let dimensions = $state(1536);
	let apiKey = $state('');
	let hasApiKey = $state(false);
	let apiKeySource: 'secret' | 'env' | 'none' = $state('none');
	let clearApiKey = $state(false);
	let allowPrivateEndpoints = $state(false);

	let rrfK = $state(60);
	let lexicalWeight = $state(1.0);
	let semanticWeight = $state(1.0);
	let minSimilarity = $state(0.25);
	let queryTimeoutMs = $state(2500);
	let hybridIndexSlugs: string[] = $state(['frontend', 'admin']);
	let visionCaptioningEnabled = $state(false);
	let visionModel = $state('');
	let captionPrivateAssets = $state(false);
	let embedPrivateAssets = $state(false);
	let relatedContentTypes = $state<string[]>([]);

	function toggleRelatedType(type: string, checked: boolean) {
		relatedContentTypes = checked
			? Array.from(new Set([...relatedContentTypes, type]))
			: relatedContentTypes.filter((t) => t !== type);
	}

	let playgroundQuery = $state('');
	let playgroundMode = $state('hybrid');
	let playgroundSlug = $state('frontend');
	let playgroundResult: PlaygroundResponse | null = $state(null);
	let playgroundError: string | null = $state(null);

	let confirmBackfillMode: 'backfill' | 'prune' | null = $state(null);

	let loadSequence = 0;
	let searchSequence = 0;
	let loadAbort: AbortController | null = null;
	let searchAbort: AbortController | null = null;

	const selectedProviderInfo = $derived(
		providers.find((item) => item.name === provider) ?? {
			name: provider,
			label: provider,
			requiresApiKey: provider !== 'ollama',
			supportsVisionCaptioning: true,
		},
	);

	const effectiveTargetEndpoint = $derived(
		endpoint.trim() !== '' ? endpoint.trim().replace(/\/+$/, '') : (PRESETS[provider]?.endpoint ?? ''),
	);

	const endpointOrProviderChanged = $derived(
		savedSnapshot !== null &&
			(provider !== savedSnapshot.provider || effectiveTargetEndpoint !== savedSnapshot.resolvedEndpoint),
	);

	const storedSecretNeedsKeyUpdate = $derived(
		apiKeySource === 'secret' && endpointOrProviderChanged && apiKey.trim() === '' && !clearApiKey,
	);

	const envKeyNeedsKeyUpdate = $derived(
		apiKeySource === 'env' &&
			endpointOrProviderChanged &&
			provider !== 'ollama' &&
			apiKey.trim() === '',
	);

	const halfvecUnsupportedWarning = $derived(
		dimensions > 2000 && pgvector !== null && pgvector.installed && !pgvector.halfvecSupported,
	);

	const validationErrors = $derived.by(() => {
		const errors: Record<string, string> = {};
		if (model.trim() === '') {
			errors.model = 'Embedding model name is required.';
		}
		if (!Number.isInteger(dimensions) || dimensions < 64 || dimensions > 4000) {
			errors.dimensions = 'Dimensions must be an integer between 64 and 4000.';
		}
		if (!Number.isInteger(rrfK) || rrfK < 1 || rrfK > 200) {
			errors.rrfK = 'RRF k must be an integer between 1 and 200.';
		}
		if (!Number.isFinite(lexicalWeight) || lexicalWeight < 0 || lexicalWeight > 10) {
			errors.lexicalWeight = 'Lexical weight must be between 0.0 and 10.0.';
		}
		if (!Number.isFinite(semanticWeight) || semanticWeight < 0 || semanticWeight > 10) {
			errors.semanticWeight = 'Semantic weight must be between 0.0 and 10.0.';
		}
		if (!Number.isFinite(minSimilarity) || minSimilarity < 0 || minSimilarity > 1) {
			errors.minSimilarity = 'Min similarity must be between 0.0 and 1.0.';
		}
		if (!Number.isInteger(queryTimeoutMs) || queryTimeoutMs < 500 || queryTimeoutMs > 10000) {
			errors.queryTimeoutMs = 'Timeout must be an integer between 500 and 10000 ms.';
		}
		if (storedSecretNeedsKeyUpdate) {
			errors.apiKey = 'Changing provider or endpoint while an encrypted API key is stored requires re-entering or clearing the key.';
		} else if (envKeyNeedsKeyUpdate) {
			errors.apiKey = 'Changing provider or endpoint while an environment API key is active requires entering a new API key (or switching to Ollama).';
		}
		return errors;
	});

	const hasValidationErrors = $derived(Object.keys(validationErrors).length > 0);

	const isDirty = $derived.by(() => {
		if (!savedSnapshot) return false;
		if (apiKey.trim() !== '' || clearApiKey) return true;
		const normalizedCurrentSlugs = [...hybridIndexSlugs].sort().join(',');
		const normalizedSavedSlugs = [...savedSnapshot.hybridIndexSlugs].sort().join(',');
		const normalizedCurrentRelated = [...relatedContentTypes].sort().join(',');
		const normalizedSavedRelated = [...savedSnapshot.relatedContentTypes].sort().join(',');
		return (
			provider !== savedSnapshot.provider ||
			endpoint.trim() !== savedSnapshot.endpoint ||
			model.trim() !== savedSnapshot.model ||
			dimensions !== savedSnapshot.dimensions ||
			rrfK !== savedSnapshot.rrfK ||
			lexicalWeight !== savedSnapshot.lexicalWeight ||
			semanticWeight !== savedSnapshot.semanticWeight ||
			minSimilarity !== savedSnapshot.minSimilarity ||
			queryTimeoutMs !== savedSnapshot.queryTimeoutMs ||
			normalizedCurrentSlugs !== normalizedSavedSlugs ||
			normalizedCurrentRelated !== normalizedSavedRelated ||
			visionCaptioningEnabled !== savedSnapshot.visionCaptioningEnabled ||
			visionModel.trim() !== savedSnapshot.visionModel ||
			captionPrivateAssets !== savedSnapshot.captionPrivateAssets ||
			embedPrivateAssets !== savedSnapshot.embedPrivateAssets
		);
	});

	const busy = $derived(saving || refreshing || testing || backfilling);

	function extractErrorMessage(err: unknown, fallback: string): string {
		if (err && typeof err === 'object') {
			const record = err as Record<string, unknown>;
			const body = record.body;
			if (body && typeof body === 'object') {
				const bodyError = (body as Record<string, unknown>).error ?? (body as Record<string, unknown>).detail;
				if (typeof bodyError === 'string' && bodyError.trim() !== '') {
					return bodyError;
				}
			}
			if (typeof record.message === 'string' && record.message.trim() !== '') {
				return record.message;
			}
		}
		return fallback;
	}

	function extractErrorStatus(err: unknown): number | null {
		if (err && typeof err === 'object') {
			const status = (err as Record<string, unknown>).status;
			if (typeof status === 'number') {
				return status;
			}
		}
		return null;
	}

	function isReauthRedirectError(err: unknown): boolean {
		if (err && typeof err === 'object') {
			const body = (err as Record<string, unknown>).body;
			if (body && typeof body === 'object') {
				return (body as Record<string, unknown>).code === 'reauthentication_required';
			}
		}
		return false;
	}

	function applyStateResponse(data: StateResponse, resetForm = true): void {
		providers = data.providers ?? [];
		pgvector = data.pgvector ?? null;
		indexes = data.indexes ?? [];

		if (indexes.length > 0 && !indexes.some((idx) => idx.slug === playgroundSlug)) {
			playgroundSlug = indexes.find((idx) => idx.slug === 'frontend')?.slug ?? indexes[0].slug;
		} else if (indexes.length === 0) {
			playgroundSlug = '';
		}

		const cfg = data.config;
		if (!cfg) {
			return;
		}

		hasApiKey = Boolean(cfg.hasApiKey);
		apiKeySource = cfg.apiKeySource ?? (cfg.hasApiKey ? 'secret' : 'none');
		allowPrivateEndpoints = Boolean(cfg.allowPrivateEndpoints);

		savedSnapshot = {
			provider: cfg.provider ?? 'openai',
			endpoint: cfg.endpoint ?? '',
			resolvedEndpoint: cfg.resolvedEndpoint ?? PRESETS[cfg.provider ?? 'openai']?.endpoint ?? '',
			model: cfg.model ?? 'text-embedding-3-small',
			dimensions: Number(cfg.dimensions ?? 1536),
			rrfK: Number(cfg.rrfK ?? 60),
			lexicalWeight: Number(cfg.lexicalWeight ?? 1.0),
			semanticWeight: Number(cfg.semanticWeight ?? 1.0),
			minSimilarity: Number(cfg.minSimilarity ?? 0.25),
			queryTimeoutMs: Number(cfg.queryTimeoutMs ?? 2500),
			hybridIndexSlugs: Array.isArray(cfg.hybridIndexSlugs) ? [...cfg.hybridIndexSlugs] : ['frontend', 'admin'],
			visionCaptioningEnabled: Boolean(cfg.visionCaptioningEnabled),
			visionModel: cfg.visionModel ?? '',
			captionPrivateAssets: Boolean(cfg.captionPrivateAssets),
			embedPrivateAssets: Boolean(cfg.embedPrivateAssets),
			relatedContentTypes: Array.isArray(cfg.relatedContentTypes) ? [...cfg.relatedContentTypes] : [],
		};

		if (resetForm) {
			provider = savedSnapshot.provider;
			endpoint = savedSnapshot.endpoint;
			model = savedSnapshot.model;
			dimensions = savedSnapshot.dimensions;
			rrfK = savedSnapshot.rrfK;
			lexicalWeight = savedSnapshot.lexicalWeight;
			semanticWeight = savedSnapshot.semanticWeight;
			minSimilarity = savedSnapshot.minSimilarity;
			queryTimeoutMs = savedSnapshot.queryTimeoutMs;
			hybridIndexSlugs = [...savedSnapshot.hybridIndexSlugs];
			visionCaptioningEnabled = savedSnapshot.visionCaptioningEnabled;
			visionModel = savedSnapshot.visionModel;
			captionPrivateAssets = savedSnapshot.captionPrivateAssets;
			embedPrivateAssets = savedSnapshot.embedPrivateAssets;
			relatedContentTypes = [...savedSnapshot.relatedContentTypes];
			apiKey = '';
			clearApiKey = false;
		}
	}

	async function loadConfig(options: { initial?: boolean; resetForm?: boolean } = {}): Promise<void> {
		const initial = options.initial ?? false;
		const resetForm = options.resetForm ?? true;
		const seq = ++loadSequence;
		loadAbort?.abort();
		loadAbort = new AbortController();

		if (initial) {
			loading = true;
			loadError = null;
			loadErrorStatus = null;
		} else {
			refreshing = true;
		}

		try {
			const data = (await api.request(
				'/admin/plugins/iikiti-semantic-search/config',
				{ method: 'GET', signal: loadAbort.signal },
			)) as StateResponse;
			if (seq !== loadSequence) return;
			applyStateResponse(data, resetForm);
		} catch (err: unknown) {
			if (seq !== loadSequence || isReauthRedirectError(err)) return;
			if (err instanceof DOMException && err.name === 'AbortError') return;
			const msg = extractErrorMessage(err, 'Failed to load semantic search configuration.');
			if (initial) {
				loadError = msg;
				loadErrorStatus = extractErrorStatus(err);
			} else {
				banner = { kind: 'error', text: msg };
			}
		} finally {
			if (seq === loadSequence) {
				loading = false;
				refreshing = false;
			}
		}
	}

	function handleProviderChange(nextProvider: string): void {
		const preset = PRESETS[nextProvider];
		provider = nextProvider;
		if (!preset) return;

		if (endpoint.trim() === '' || ALL_PRESET_ENDPOINTS.has(endpoint.trim())) {
			endpoint = '';
		}
		model = preset.model;
		dimensions = preset.dimensions;
		visionModel = '';
	}

	function toggleIndexSlug(slug: string, checked: boolean): void {
		if (checked) {
			if (!hybridIndexSlugs.includes(slug)) {
				hybridIndexSlugs = [...hybridIndexSlugs, slug];
			}
		} else {
			hybridIndexSlugs = hybridIndexSlugs.filter((item) => item !== slug);
		}
	}

	function handleClearApiKeyToggle(checked: boolean): void {
		clearApiKey = checked;
		if (checked) {
			apiKey = '';
		}
	}

	function handleApiKeyInput(value: string): void {
		apiKey = value;
		if (value.trim() !== '' && clearApiKey) {
			clearApiKey = false;
		}
	}

	function handleVisionEnabledToggle(checked: boolean): void {
		visionCaptioningEnabled = checked;
		if (!checked) {
			captionPrivateAssets = false;
		}
	}

	async function saveConfig(event: SubmitEvent): Promise<void> {
		event.preventDefault();
		if (busy || hasValidationErrors) return;

		saving = true;
		banner = null;

		const body: Record<string, unknown> = {
			provider,
			endpoint: endpoint.trim(),
			model: model.trim(),
			dimensions: Number(dimensions),
			rrfK: Number(rrfK),
			lexicalWeight: Number(lexicalWeight),
			semanticWeight: Number(semanticWeight),
			minSimilarity: Number(minSimilarity),
			queryTimeoutMs: Number(queryTimeoutMs),
			hybridIndexSlugs,
			visionCaptioningEnabled,
			visionModel: visionModel.trim(),
			captionPrivateAssets: visionCaptioningEnabled ? captionPrivateAssets : false,
			embedPrivateAssets,
			relatedContentTypes,
		};
		if (clearApiKey) {
			body.clearApiKey = true;
		} else if (apiKey.trim() !== '') {
			body.apiKey = apiKey.trim();
		}

		try {
			const data = (await api.request(
				'/admin/plugins/iikiti-semantic-search/config',
				{ method: 'PUT', body: JSON.stringify(body) },
			)) as StateResponse;
			applyStateResponse(data, true);
			banner = { kind: 'success', text: 'Semantic search settings saved.' };
		} catch (err: unknown) {
			if (isReauthRedirectError(err)) return;
			banner = { kind: 'error', text: extractErrorMessage(err, 'Failed to save configuration.') };
		} finally {
			saving = false;
		}
	}

	async function testConnection(): Promise<void> {
		if (busy || isDirty) return;
		testing = true;
		banner = null;
		try {
			const res = (await api.request(
				'/admin/plugins/iikiti-semantic-search/test',
				{ method: 'POST' },
			)) as { ok: boolean; latencyMs?: number; dimensions?: number; error?: string };
			banner = res.ok
				? {
						kind: 'success',
						text: `Connected to ${provider} (${model}) — ${res.dimensions ?? dimensions} dimensions in ${res.latencyMs ?? 0} ms.`,
					}
				: { kind: 'error', text: res.error ?? 'Connection test failed.' };
		} catch (err: unknown) {
			if (isReauthRedirectError(err)) return;
			banner = { kind: 'error', text: extractErrorMessage(err, 'Connection test failed.') };
		} finally {
			testing = false;
		}
	}

	async function executeBackfill(pruneStale: boolean): Promise<void> {
		confirmBackfillMode = null;
		if (busy || isDirty) return;

		backfilling = true;
		banner = null;
		try {
			const res = (await api.request(
				'/admin/plugins/iikiti-semantic-search/backfill',
				{ method: 'POST', body: JSON.stringify({ pruneStale }) },
			)) as {
				ok: boolean;
				queuedIndexes?: string[];
				prunedRows?: number;
				error?: string;
				pgvector?: PgvectorStatus;
			};

			if (res.pgvector) {
				pgvector = res.pgvector;
			}
			const queuedText = (res.queuedIndexes ?? []).join(', ') || 'none';
			const prunedPart = pruneStale ? ` Pruned ${res.prunedRows ?? 0} stale embedding chunk(s).` : '';
			banner = {
				kind: 'success',
				text: `Schema initialized and backfill queued for: ${queuedText}.${prunedPart}`,
			};
			await loadConfig({ initial: false, resetForm: false });
		} catch (err: unknown) {
			if (isReauthRedirectError(err)) return;
			banner = { kind: 'error', text: extractErrorMessage(err, 'Failed to initialize or queue backfill.') };
		} finally {
			backfilling = false;
		}
	}

	async function runPlaygroundSearch(event: SubmitEvent): Promise<void> {
		event.preventDefault();
		const q = playgroundQuery.trim();
		if (q === '' || playgroundSlug === '' || searching) return;

		const seq = ++searchSequence;
		searchAbort?.abort();
		searchAbort = new AbortController();

		searching = true;
		playgroundError = null;

		try {
			const qs = new URLSearchParams({
				q,
				slug: playgroundSlug,
				mode: playgroundMode,
				debug: '1',
				limit: '10',
			});
			const res = (await api.request(
				`/admin/search/query?${qs.toString()}`,
				{ method: 'GET', signal: searchAbort.signal },
			)) as PlaygroundResponse;
			if (seq !== searchSequence) return;
			playgroundResult = res;
		} catch (err: unknown) {
			if (seq !== searchSequence || isReauthRedirectError(err)) return;
			if (err instanceof DOMException && err.name === 'AbortError') return;
			playgroundError = extractErrorMessage(err, 'Search failed.');
		} finally {
			if (seq === searchSequence) {
				searching = false;
			}
		}
	}

	function parseHighlightTokens(snippet: string | undefined): SnippetToken[] {
		if (!snippet) return [];
		const parts = snippet.split(/(<mark>|<\/mark>)/);
		const tokens: SnippetToken[] = [];
		let insideMark = false;
		for (const part of parts) {
			if (part === '<mark>') {
				insideMark = true;
			} else if (part === '</mark>') {
				insideMark = false;
			} else if (part !== '') {
				tokens.push({ text: part, highlight: insideMark });
			}
		}
		return tokens;
	}

	function formatScore(value: number | null | undefined): string {
		if (value === null || value === undefined || !Number.isFinite(value)) {
			return '—';
		}
		return value.toFixed(4);
	}

	onMount(() => {
		void loadConfig({ initial: true, resetForm: true });
	});

	onDestroy(() => {
		loadAbort?.abort();
		searchAbort?.abort();
	});
</script>

<div class="max-w-6xl space-y-6">
	<PageHeader
		title="Semantic & Hybrid Search"
		description="Combine PostgreSQL tsvector full-text ranking with pgvector Reciprocal Rank Fusion (RRF) across CMS content and DAM assets."
	/>

	{#if loadError}
		<div class="admin-card border-danger bg-danger-subtle p-4 flex items-center justify-between gap-4" role="alert">
			<p class="text-sm text-danger font-medium">{loadError}</p>
			{#if loadErrorStatus !== 403}
				<button type="button" class="admin-btn admin-btn-secondary admin-btn-sm" onclick={() => loadConfig({ initial: true })}>
					Retry
				</button>
			{/if}
		</div>
	{:else if loading}
		<div role="status" aria-live="polite">
			<LoadingState label="Loading semantic search configuration…" />
		</div>
	{:else}
		{#if banner}
			<div
				class="admin-card p-3.5 flex items-center justify-between gap-4 {banner.kind === 'error'
					? 'border-danger bg-danger-subtle text-danger'
					: banner.kind === 'warning'
						? 'border-warning bg-warning-subtle text-warning'
						: 'border-success bg-success-subtle text-success'}"
				role={banner.kind === 'error' ? 'alert' : 'status'}
				aria-live={banner.kind === 'error' ? 'assertive' : 'polite'}
			>
				<span class="text-sm font-medium">{banner.text}</span>
				<button
					type="button"
					class="admin-btn admin-btn-ghost admin-btn-sm"
					aria-label="Dismiss notification"
					onclick={() => (banner = null)}
				>
					Dismiss
				</button>
			</div>
		{/if}

		{#if isDirty}
			<div class="admin-card border-warning bg-warning-subtle px-4 py-2.5 flex items-center justify-between gap-3" role="status" aria-live="polite">
				<span class="text-sm text-warning font-medium">You have unsaved configuration changes. Save settings before testing connection or running backfill.</span>
			</div>
		{/if}

		<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 items-start">
			<!-- Status & Capability -->
			<section class="admin-card" aria-labelledby="sem-status-heading">
				<div class="admin-card-header flex items-center justify-between gap-3">
					<h2 id="sem-status-heading" class="text-base font-semibold text-text">pgvector Status</h2>
					{#if pgvector?.schemaReady}
						<Badge status="success">Ready ({pgvector.installedVersion ?? 'active'})</Badge>
					{:else if pgvector?.available}
						<Badge status="warning">Needs Init ({pgvector.availableVersion ?? 'available'})</Badge>
					{:else}
						<Badge status="danger">Unavailable (Lexical Fallback)</Badge>
					{/if}
				</div>
				<div class="admin-card-body space-y-4">
					<p class="text-sm text-text-muted">{pgvector?.message}</p>

					{#if pgvector}
						<dl class="grid grid-cols-2 gap-2 text-xs bg-surface-hover rounded-lg p-3 border border-border">
							<div>
								<dt class="text-text-muted">Extension version</dt>
								<dd class="font-medium text-text">{pgvector.installedVersion ?? pgvector.availableVersion ?? 'Not installed'}</dd>
							</div>
							<div>
								<dt class="text-text-muted">halfvec (&gt;2000 dims)</dt>
								<dd class="font-medium text-text">{pgvector.halfvecSupported ? 'Supported (0.7.0+)' : 'Not supported'}</dd>
							</div>
							<div>
								<dt class="text-text-muted">HNSW iterative scan</dt>
								<dd class="font-medium text-text">{pgvector.iterativeScanSupported ? 'Supported (0.8.0+)' : 'Standard scan'}</dd>
							</div>
							<div>
								<dt class="text-text-muted">Credentials source</dt>
								<dd class="font-medium text-text">
									{#if apiKeySource === 'secret'}
										Encrypted (SecretsApi)
									{:else if apiKeySource === 'env'}
										Environment (SEMANTIC_SEARCH_API_KEY)
									{:else}
										None configured
									{/if}
								</dd>
							</div>
						</dl>
					{/if}

					<div class="overflow-x-auto">
						<table class="admin-table">
							<thead>
								<tr>
									<th scope="col">Index</th>
									<th scope="col">Engine</th>
									<th scope="col">Hybrid</th>
									<th scope="col">Embedded</th>
									<th scope="col">Chunks</th>
								</tr>
							</thead>
							<tbody>
								{#if indexes.length === 0}
									<tr>
										<td colspan="5" class="text-center text-text-muted py-4">No enabled search indexes found.</td>
									</tr>
								{:else}
									{#each indexes as idx (idx.slug)}
										<tr>
											<td class="font-medium">{idx.name} <span class="text-text-muted text-xs">({idx.slug})</span></td>
											<td><code class="text-xs">{idx.engine}</code></td>
											<td>
												<Badge status={idx.hybridEnabled ? 'info' : 'warning'} outline>
													{idx.hybridEnabled ? 'On' : 'Off'}
												</Badge>
											</td>
											<td class="tabular-nums">{idx.coverage.embeddedObjects} / {idx.coverage.indexedObjects}</td>
											<td class="tabular-nums">{idx.coverage.chunkCount}</td>
										</tr>
									{/each}
								{/if}
							</tbody>
						</table>
					</div>
				</div>
			</section>

			<!-- Configuration -->
			<section class="admin-card" aria-labelledby="sem-config-heading">
				<div class="admin-card-header">
					<h2 id="sem-config-heading" class="text-base font-semibold text-text">Provider & Ranking Configuration</h2>
				</div>
				<form class="admin-card-body space-y-5" onsubmit={saveConfig}>
					<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
						<div class="space-y-1.5">
							<label for="sem-provider" class="block text-sm font-medium text-text">Embedding Provider</label>
							<select
								id="sem-provider"
								class="admin-input admin-input-md"
								value={provider}
								onchange={(e) => handleProviderChange((e.currentTarget as HTMLSelectElement).value)}
							>
								{#each providers as p (p.name)}
									<option value={p.name}>{p.label}</option>
								{/each}
							</select>
						</div>

						<div class="space-y-1.5">
							<label for="sem-model" class="block text-sm font-medium text-text">Embedding Model</label>
							<input
								id="sem-model"
								class="admin-input admin-input-md"
								type="text"
								required
								maxlength="128"
								bind:value={model}
								aria-invalid={Boolean(validationErrors.model)}
								aria-describedby={validationErrors.model ? 'sem-model-err' : undefined}
							/>
							{#if validationErrors.model}
								<p id="sem-model-err" class="text-xs text-danger">{validationErrors.model}</p>
							{/if}
						</div>

						<div class="sm:col-span-2 space-y-1.5">
							<label for="sem-endpoint" class="block text-sm font-medium text-text">
								Endpoint URL <span class="text-text-muted font-normal">(optional override)</span>
							</label>
							<input
								id="sem-endpoint"
								class="admin-input admin-input-md"
								type="url"
								bind:value={endpoint}
								placeholder={PRESETS[provider]?.endpoint ?? ''}
								aria-describedby="sem-endpoint-help"
							/>
							<p id="sem-endpoint-help" class="text-xs text-text-muted">
								{#if allowPrivateEndpoints}
									Private/localhost endpoints permitted via <code>SEMANTIC_SEARCH_ALLOW_PRIVATE_ENDPOINTS=true</code>.
								{:else}
									Public HTTPS endpoints only (localhost/private/HTTP blocked by SSRF policy).
								{/if}
							</p>
						</div>

						<div class="space-y-1.5">
							<label for="sem-dimensions" class="block text-sm font-medium text-text">Dimensions</label>
							<input
								id="sem-dimensions"
								class="admin-input admin-input-md"
								type="number"
								min="64"
								max="4000"
								required
								bind:value={dimensions}
								aria-invalid={Boolean(validationErrors.dimensions)}
								aria-describedby={validationErrors.dimensions ? 'sem-dimensions-err' : undefined}
							/>
							{#if validationErrors.dimensions}
								<p id="sem-dimensions-err" class="text-xs text-danger">{validationErrors.dimensions}</p>
							{:else if halfvecUnsupportedWarning}
								<p class="text-xs text-warning">Dimensions over 2000 require pgvector 0.7.0+ halfvec support.</p>
							{/if}
						</div>

						<div class="space-y-1.5">
							<label for="sem-timeout" class="block text-sm font-medium text-text">Query Timeout (ms)</label>
							<input
								id="sem-timeout"
								class="admin-input admin-input-md"
								type="number"
								min="500"
								max="10000"
								required
								bind:value={queryTimeoutMs}
								aria-invalid={Boolean(validationErrors.queryTimeoutMs)}
								aria-describedby={validationErrors.queryTimeoutMs ? 'sem-timeout-err' : undefined}
							/>
							{#if validationErrors.queryTimeoutMs}
								<p id="sem-timeout-err" class="text-xs text-danger">{validationErrors.queryTimeoutMs}</p>
							{/if}
						</div>

						<div class="sm:col-span-2 space-y-2">
							<label for="sem-api-key" class="block text-sm font-medium text-text">
								API Key
								{#if !selectedProviderInfo.requiresApiKey}
									<span class="text-text-muted font-normal">(optional for {selectedProviderInfo.label})</span>
								{:else if apiKeySource === 'secret'}
									<span class="text-success font-normal">(stored encrypted in SecretsApi)</span>
								{:else if apiKeySource === 'env'}
									<span class="text-text-muted font-normal">(active via SEMANTIC_SEARCH_API_KEY env)</span>
								{/if}
							</label>
							<input
								id="sem-api-key"
								class="admin-input admin-input-md"
								type="password"
								autocomplete="new-password"
								disabled={clearApiKey}
								value={apiKey}
								oninput={(e) => handleApiKeyInput((e.currentTarget as HTMLInputElement).value)}
								placeholder={hasApiKey
									? 'Leave blank to keep existing key, or paste new key to replace'
									: selectedProviderInfo.requiresApiKey
										? 'Enter provider API key'
										: 'Optional Bearer token'}
								aria-invalid={Boolean(validationErrors.apiKey)}
								aria-describedby={validationErrors.apiKey ? 'sem-api-key-err sem-api-key-help' : 'sem-api-key-help'}
							/>
							{#if validationErrors.apiKey}
								<p id="sem-api-key-err" class="text-xs text-danger">{validationErrors.apiKey}</p>
							{/if}
							<p id="sem-api-key-help" class="text-xs text-text-muted">
								{#if apiKeySource === 'env'}
									Using environment variable fallback. Entering a key above overrides it with an encrypted per-application secret.
								{:else if apiKeySource === 'secret'}
									Stored keys are encrypted via XChaCha20-Poly1305 and never returned in API responses.
								{:else}
									Keys entered here are stored encrypted via SecretsApi.
								{/if}
							</p>
							{#if apiKeySource === 'secret'}
								<div class="flex items-center gap-2 pt-0.5">
									<input
										id="sem-clear-api-key"
										type="checkbox"
										checked={clearApiKey}
										onchange={(e) => handleClearApiKeyToggle((e.currentTarget as HTMLInputElement).checked)}
									/>
									<label for="sem-clear-api-key" class="text-sm text-text">Clear stored encrypted API key on save</label>
								</div>
							{/if}
						</div>
					</div>

					<fieldset class="border-t border-border pt-4 space-y-3">
						<legend class="text-sm font-semibold text-text">RRF Ranking Tuning</legend>
						<div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
							<div class="space-y-1">
								<label for="sem-rrf-k" class="block text-xs font-medium text-text-muted">RRF k</label>
								<input
									id="sem-rrf-k"
									class="admin-input admin-input-sm"
									type="number"
									min="1"
									max="200"
									required
									bind:value={rrfK}
									aria-invalid={Boolean(validationErrors.rrfK)}
									aria-describedby={validationErrors.rrfK ? 'sem-rrf-k-err' : undefined}
								/>
								{#if validationErrors.rrfK}
									<p id="sem-rrf-k-err" class="text-xs text-danger">{validationErrors.rrfK}</p>
								{/if}
							</div>
							<div class="space-y-1">
								<label for="sem-lex-w" class="block text-xs font-medium text-text-muted">Lexical Weight</label>
								<input
									id="sem-lex-w"
									class="admin-input admin-input-sm"
									type="number"
									step="0.1"
									min="0"
									max="10"
									required
									bind:value={lexicalWeight}
									aria-invalid={Boolean(validationErrors.lexicalWeight)}
									aria-describedby={validationErrors.lexicalWeight ? 'sem-lex-w-err' : undefined}
								/>
								{#if validationErrors.lexicalWeight}
									<p id="sem-lex-w-err" class="text-xs text-danger">{validationErrors.lexicalWeight}</p>
								{/if}
							</div>
							<div class="space-y-1">
								<label for="sem-vec-w" class="block text-xs font-medium text-text-muted">Semantic Weight</label>
								<input
									id="sem-vec-w"
									class="admin-input admin-input-sm"
									type="number"
									step="0.1"
									min="0"
									max="10"
									required
									bind:value={semanticWeight}
									aria-invalid={Boolean(validationErrors.semanticWeight)}
									aria-describedby={validationErrors.semanticWeight ? 'sem-vec-w-err' : undefined}
								/>
								{#if validationErrors.semanticWeight}
									<p id="sem-vec-w-err" class="text-xs text-danger">{validationErrors.semanticWeight}</p>
								{/if}
							</div>
							<div class="space-y-1">
								<label for="sem-min-sim" class="block text-xs font-medium text-text-muted">Min Similarity</label>
								<input
									id="sem-min-sim"
									class="admin-input admin-input-sm"
									type="number"
									step="0.05"
									min="0"
									max="1"
									required
									bind:value={minSimilarity}
									aria-invalid={Boolean(validationErrors.minSimilarity)}
									aria-describedby={validationErrors.minSimilarity ? 'sem-min-sim-err' : undefined}
								/>
								{#if validationErrors.minSimilarity}
									<p id="sem-min-sim-err" class="text-xs text-danger">{validationErrors.minSimilarity}</p>
								{/if}
							</div>
						</div>
					</fieldset>

					<fieldset class="border-t border-border pt-4 space-y-2.5">
						<legend class="text-sm font-semibold text-text">Hybrid-Enabled Indexes</legend>
						{#if indexes.length === 0}
							<p class="text-xs text-text-muted">No enabled search indexes are available.</p>
						{:else}
							<div class="space-y-2">
								{#each indexes as idx (idx.slug)}
									{@const enabledByIndexOption = idx.engine !== 'postgresql_hybrid' && idx.hybridEnabled && !(savedSnapshot?.hybridIndexSlugs.includes(idx.slug) ?? false)}
									{@const lockedOn = idx.engine === 'postgresql_hybrid' || enabledByIndexOption}
									<div class="flex items-start gap-2.5">
										<input
											id={`sem-idx-${idx.slug}`}
											type="checkbox"
											checked={lockedOn || hybridIndexSlugs.includes(idx.slug)}
											disabled={lockedOn}
											onchange={(e) => toggleIndexSlug(idx.slug, (e.currentTarget as HTMLInputElement).checked)}
											class="mt-1"
										/>
										<label for={`sem-idx-${idx.slug}`} class="text-sm text-text">
											{idx.name} (<code class="text-xs">{idx.slug}</code>)
											{#if idx.systemLocked}
												<span class="text-xs text-text-muted">— overlay mode (keeps system lock)</span>
											{:else if idx.engine === 'postgresql_hybrid'}
												<span class="text-xs text-text-muted">— always hybrid via engine</span>
											{:else if enabledByIndexOption}
												<span class="text-xs text-text-muted">— enabled via index option <code>hybrid_enabled</code></span>
											{/if}
										</label>
									</div>
								{/each}
							</div>
						{/if}
					</fieldset>

					<fieldset class="border-t border-border pt-4 space-y-3">
						<legend class="text-sm font-semibold text-text">Privacy & Opt-In DAM Visual Captioning</legend>

						<div class="rounded-lg border border-warning bg-warning-subtle p-3 space-y-2">
							<div class="flex items-start gap-2.5">
								<input
									id="sem-embed-private"
									type="checkbox"
									class="mt-1"
									bind:checked={embedPrivateAssets}
								/>
								<label for="sem-embed-private" class="text-sm text-text font-medium">
									Allow embedding text from private/expired DAM assets on internal/admin indexes
								</label>
							</div>
							<p class="text-xs text-text-muted pl-6">
								Disabled by default. Frontend indexes never embed private or expired <code>make_private</code> assets; sensitive user, site, application, and API token records are always excluded. Enabling sends private DAM metadata/<code>extracted_text</code> to <strong>{selectedProviderInfo.label}</strong> (<code>{effectiveTargetEndpoint}</code>).
							</p>
						</div>

						<div class="rounded-lg border border-warning bg-warning-subtle p-3 space-y-2">
							<div class="text-sm text-text font-medium">Related Content vector index opt-ins</div>
							<p class="text-xs text-text-muted">
								All off by default. Checked types are added to the <code>frontend</code> index <code>public_types</code> (so they will also appear in public search results) and queued for embedding backfill. Prices and stock counts are never embedded.
							</p>
							<div class="flex flex-wrap gap-4 pt-1">
								{#each [['product', 'Products'], ['event', 'Events'], ['customcontententry', 'Custom Content Entries (Docs)']] as [typeKey, typeLabel]}
									<label class="flex items-center gap-2 text-sm text-text">
										<input
											type="checkbox"
											checked={relatedContentTypes.includes(typeKey)}
											onchange={(e) => toggleRelatedType(typeKey, (e.currentTarget as HTMLInputElement).checked)}
										/>
										{typeLabel}
									</label>
								{/each}
							</div>
						</div>

						<div class="flex items-start gap-2.5 pt-1">
							<input
								id="sem-vision-enabled"
								type="checkbox"
								class="mt-1"
								checked={visionCaptioningEnabled}
								onchange={(e) => handleVisionEnabledToggle((e.currentTarget as HTMLInputElement).checked)}
								disabled={!selectedProviderInfo.supportsVisionCaptioning}
							/>
							<label for="sem-vision-enabled" class="text-sm text-text">
								Enable opt-in AI image captioning for DAM visual assets
								{#if !selectedProviderInfo.supportsVisionCaptioning}
									<span class="text-xs text-text-muted">(not supported by {selectedProviderInfo.label})</span>
								{/if}
							</label>
						</div>

						{#if visionCaptioningEnabled}
							<div class="pl-6 space-y-3">
								<p class="text-xs text-text-muted">
									Requires the <code>semantic-image-caption</code> DAM workflow (seeded disabled by default) to be enabled. Prefers generated raster thumbnail variants (falls back to the source raster image &le; 2 MB when no variant exists).
								</p>
								<div class="space-y-1">
									<label for="sem-vision-model" class="block text-xs font-medium text-text-muted">Vision Model (optional)</label>
									<input
										id="sem-vision-model"
										class="admin-input admin-input-sm"
										type="text"
										maxlength="128"
										bind:value={visionModel}
										placeholder={PRESETS[provider]?.visionModel ?? ''}
									/>
								</div>
								<div class="rounded-lg border border-warning bg-warning-subtle p-3">
									<div class="flex items-start gap-2.5">
										<input
											id="sem-caption-private"
											type="checkbox"
											class="mt-1"
											bind:checked={captionPrivateAssets}
										/>
										<label for="sem-caption-private" class="text-sm text-text font-medium">
											Also send private/expired DAM images to <strong>{selectedProviderInfo.label}</strong> for captioning
										</label>
									</div>
								</div>
							</div>
						{/if}
					</fieldset>

					<div class="flex flex-wrap gap-2.5 border-t border-border pt-4">
						<button type="submit" class="admin-btn admin-btn-primary admin-btn-md" disabled={busy || hasValidationErrors}>
							{saving ? 'Saving…' : 'Save Settings'}
						</button>
						<button
							type="button"
							class="admin-btn admin-btn-secondary admin-btn-md"
							disabled={busy || isDirty}
							title={isDirty ? 'Save settings first to test the updated configuration.' : undefined}
							onclick={testConnection}
						>
							{testing ? 'Testing…' : 'Test Connection'}
						</button>
						<button
							type="button"
							class="admin-btn admin-btn-secondary admin-btn-md"
							disabled={busy || isDirty}
							title={isDirty ? 'Save settings first before initializing or backfilling.' : undefined}
							onclick={() => (confirmBackfillMode = 'backfill')}
						>
							{backfilling ? 'Queueing…' : 'Initialize & Backfill'}
						</button>
						<button
							type="button"
							class="admin-btn admin-btn-secondary admin-btn-md"
							disabled={busy || isDirty}
							title="Delete vectors from old providers/models/dimensions and queue fresh backfill."
							onclick={() => (confirmBackfillMode = 'prune')}
						>
							Prune Stale & Backfill
						</button>
					</div>
				</form>
			</section>

			<!-- Live Playground -->
			<section class="admin-card lg:col-span-2" aria-labelledby="sem-playground-heading">
				<div class="admin-card-header">
					<h2 id="sem-playground-heading" class="text-base font-semibold text-text">Hybrid Search Playground</h2>
				</div>
				<div class="admin-card-body space-y-4">
					<form class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end" onsubmit={runPlaygroundSearch}>
						<div class="sm:col-span-6 space-y-1">
							<label for="sem-play-query" class="block text-xs font-medium text-text-muted">Search query</label>
							<input
								id="sem-play-query"
								class="admin-input admin-input-md"
								type="search"
								bind:value={playgroundQuery}
								placeholder='Try conceptual queries like "outdoor team retreat" or "refund policy"…'
								disabled={indexes.length === 0}
							/>
						</div>
						<div class="sm:col-span-2 space-y-1">
							<label for="sem-play-index" class="block text-xs font-medium text-text-muted">Index</label>
							<select
								id="sem-play-index"
								class="admin-input admin-input-md"
								bind:value={playgroundSlug}
								disabled={indexes.length === 0}
							>
								{#each indexes as idx (idx.slug)}
									<option value={idx.slug}>{idx.slug}</option>
								{/each}
							</select>
						</div>
						<div class="sm:col-span-2 space-y-1">
							<label for="sem-play-mode" class="block text-xs font-medium text-text-muted">Mode</label>
							<select
								id="sem-play-mode"
								class="admin-input admin-input-md"
								bind:value={playgroundMode}
								disabled={indexes.length === 0}
							>
								<option value="hybrid">Hybrid (RRF)</option>
								<option value="semantic">Semantic Only</option>
								<option value="lexical">Lexical Only</option>
							</select>
						</div>
						<div class="sm:col-span-2">
							<button
								type="submit"
								class="admin-btn admin-btn-primary admin-btn-md w-full"
								disabled={searching || playgroundQuery.trim() === '' || playgroundSlug === ''}
							>
								{searching ? 'Searching…' : 'Run Search'}
							</button>
						</div>
					</form>

					{#if playgroundError}
						<div class="admin-card border-danger bg-danger-subtle p-3 text-sm text-danger" role="alert">
							{playgroundError}
						</div>
					{/if}

					{#if playgroundResult}
						<div class="space-y-3">
							<p class="text-xs text-text-muted" aria-live="polite">
								Mode: <strong class="text-text">{playgroundResult.mode}</strong> •
								Total: <strong class="text-text">{playgroundResult.total}</strong> •
								{playgroundResult.elapsedMs} ms
								{#if playgroundResult.degraded && playgroundResult.degradedReason}
									<span class="text-warning font-medium"> • Degraded: {playgroundResult.degradedReason}</span>
								{/if}
							</p>
							{#if playgroundResult.hits.length === 0}
								<p class="text-sm text-text-muted" aria-live="polite">No matching objects found.</p>
							{:else}
								<div class="overflow-x-auto">
									<table class="admin-table">
										<thead>
											<tr>
												<th scope="col">ID</th>
												<th scope="col">Type</th>
												<th scope="col">Title / Name &amp; Snippet</th>
												<th scope="col">RRF</th>
												<th scope="col">Lexical</th>
												<th scope="col">Semantic</th>
											</tr>
										</thead>
										<tbody>
											{#each playgroundResult.hits as hit (`${hit.type}:${hit.id}`)}
												{@const tokens = parseHighlightTokens(hit.highlights?.snippet)}
												<tr>
													<td class="tabular-nums">{hit.id}</td>
													<td><code class="text-xs">{hit.type}</code></td>
													<td class="space-y-1">
														<div class="font-medium text-text">
															{hit.data?.title ?? hit.data?.name ?? hit.data?.asset_title ?? '—'}
														</div>
														{#if tokens.length > 0}
															<p class="text-xs text-text-muted">
																{#each tokens as tok, ti (ti)}
																	{#if tok.highlight}
																		<mark class="bg-warning-subtle text-text px-0.5 rounded">{tok.text}</mark>
																	{:else}
																		{tok.text}
																	{/if}
																{/each}
															</p>
														{/if}
													</td>
													<td class="tabular-nums">{formatScore(hit.scores?.rrf ?? hit.rank)}</td>
													<td class="tabular-nums">{formatScore(hit.scores?.lexicalScore)}</td>
													<td class="tabular-nums">{formatScore(hit.scores?.semanticScore)}</td>
												</tr>
											{/each}
										</tbody>
									</table>
								</div>
							{/if}
						</div>
					{/if}
				</div>
			</section>
		</div>
	{/if}
</div>

{#if confirmBackfillMode !== null}
	<ModalDialog
		title={confirmBackfillMode === 'prune' ? 'Prune Stale Embeddings & Backfill' : 'Initialize Schema & Queue Backfill'}
		open={true}
		onClose={() => (confirmBackfillMode = null)}
	>
		<div class="space-y-4">
			<p class="text-sm text-text">
				{#if confirmBackfillMode === 'prune'}
					This will initialize <code>pgvector</code>/schema if needed, <strong>delete existing embeddings</strong> stored under other providers, models, or dimensions, and queue async embedding jobs to re-embed matching CMS objects and DAM assets via <strong>{selectedProviderInfo.label}</strong> ({model}).
				{:else}
					This will ensure the <code>pgvector</code> extension and HNSW index exist, then dispatch async embedding jobs across your hybrid-enabled indexes via <strong>{selectedProviderInfo.label}</strong> ({model}), which may incur API usage costs.
				{/if}
			</p>
			<p class="text-xs text-text-muted">
				Target indexes: {indexes.filter((idx) => idx.hybridEnabled).map((idx) => `${idx.slug} (${idx.coverage.indexedObjects})`).join(', ') || 'none enabled'}.
			</p>
			<div class="flex justify-end gap-2 pt-2">
				<button type="button" class="admin-btn admin-btn-secondary admin-btn-sm" onclick={() => (confirmBackfillMode = null)}>
					Cancel
				</button>
				<button
					type="button"
					class="admin-btn {confirmBackfillMode === 'prune' ? 'admin-btn-danger' : 'admin-btn-primary'} admin-btn-sm"
					onclick={() => void executeBackfill(confirmBackfillMode === 'prune')}
				>
					{confirmBackfillMode === 'prune' ? 'Prune & Queue Backfill' : 'Confirm Backfill'}
				</button>
			</div>
		</div>
	</ModalDialog>
{/if}
