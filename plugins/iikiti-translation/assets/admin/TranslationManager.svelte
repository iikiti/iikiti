<script lang="ts">
	import { onMount } from 'svelte';

	type ApiClientLike = {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: any) => Promise<any>;
		put: (path: string, body?: any) => Promise<any>;
		delete: (path: string) => Promise<any>;
	};

	let { api }: { api?: ApiClientLike } = $props();

	type LocaleAgg = {
		locale: string;
		total: number;
		current: number;
		drifted: number;
		draft: number;
		inReview: number;
		missing: number;
		avgCoveragePct: number;
	};

	type DriftItem = {
		objectType: string;
		objectId: number;
		locale: string;
		sourceLocale: string;
		status: string;
		coveragePct: number;
		totalUnits: number;
		translatedUnits: number;
		aiGenerated: boolean;
		updatedAt: string;
	};

	type TranslationJobRow = {
		id: number;
		sourceObjectType: string;
		sourceObjectId: number;
		sourceLocale: string;
		targetLocale: string;
		status: string;
		providerKey: string | null;
		error: string | null;
		createdAt: string;
	};

	type TmEntry = {
		id: number;
		siteId: number;
		sourceLocale: string;
		targetLocale: string;
		sourceText: string;
		targetText: string;
		origin: string;
		qualityScore: number;
	};

	type GlossaryTerm = {
		id: number;
		siteId: number;
		sourceLocale: string;
		targetLocale: string;
		sourceTerm: string;
		targetTerm: string | null;
		doNotTranslate: boolean;
		caseSensitive: boolean;
		notes: string;
	};

	let activeTab = $state<'coverage' | 'jobs' | 'tm' | 'exchange' | 'connectors'>('coverage');
	let loading = $state(false);
	let error = $state('');
	let notice = $state('');
	let loadSeq = 0;

	let locales = $state<LocaleAgg[]>([]);
	let items = $state<DriftItem[]>([]);
	let jobs = $state<TranslationJobRow[]>([]);
	let aiAvailable = $state(false);
	let connectors = $state<Array<{ key: string; label: string; supportsAsyncWebhook: boolean; supportsGlossarySync: boolean }>>([]);
	let defaultSourceLocale = $state('en');
	let supportedLocales = $state<string[]>([]);
	let filterLocale = $state('');
	let filterStatus = $state('');

	let tmEntries = $state<TmEntry[]>([]);
	let tmSearch = $state('');
	let tmLookupText = $state('');
	let tmLookupResults = $state<Array<{ sourceText: string; targetText: string; similarity: number; exact: boolean }>>([]);
	let glossaryTerms = $state<GlossaryTerm[]>([]);
	let tmSourceText = $state('');
	let tmTargetText = $state('');
	let tmTargetLocale = $state('');
	let glossarySource = $state('');
	let glossaryTarget = $state('');
	let glossaryDnt = $state(false);

	let importFormat = $state<'xliff21' | 'json'>('xliff21');
	let importContent = $state('');
	let importPreview = $state<any>(null);
	let exportTargetLocale = $state('');
	let exportFormat = $state<'xliff21' | 'json'>('xliff21');
	let exportResult = $state('');

	let connectorKey = $state('deepl');
	let connectorAccountId = $state('');
	let connectorEnabled = $state(false);
	let connectorSecretRef = $state('');
	let connectorEndpoint = $state('');
	let connectorTestMsg = $state('');

	async function request(method: 'GET' | 'POST' | 'PUT' | 'DELETE', path: string, body?: any): Promise<any> {
		if (api) {
			if (method === 'GET') return api.get(path);
			if (method === 'POST') return api.post(path, body);
			if (method === 'PUT') return api.put(path, body);
			return api.delete(path);
		}
		const token = (window as any).__IIKITI_AUTH_TOKEN__ ?? localStorage.getItem('auth_token') ?? '';
		const siteHost = localStorage.getItem('selected_site_host') ?? '';
		const headers: Record<string, string> = { 'Content-Type': 'application/json' };
		if (token) headers['X-AUTH-TOKEN'] = token;
		if (siteHost) headers['X-SITE-HOST'] = siteHost;
		const res = await fetch(path, {
			method,
			headers,
			body: body !== undefined ? JSON.stringify(body) : undefined,
		});
		const text = await res.text();
		let data: any = null;
		try {
			data = text ? JSON.parse(text) : {};
		} catch {
			data = { error: text || `HTTP ${res.status}` };
		}
		if (!res.ok) {
			throw new Error(data?.error ?? `HTTP ${res.status}`);
		}
		return data;
	}

	async function loadDashboard() {
		const seq = ++loadSeq;
		loading = true;
		error = '';
		try {
			const params = new URLSearchParams();
			if (filterLocale) params.set('locale', filterLocale);
			if (filterStatus) params.set('status', filterStatus);
			const data = await request('GET', `/api/admin/translation/dashboard?${params}`);
			if (seq !== loadSeq) return;
			locales = data.locales ?? [];
			items = data.items ?? [];
			aiAvailable = Boolean(data.aiAvailable);
			connectors = data.connectors ?? [];
			defaultSourceLocale = data.defaultSourceLocale ?? 'en';
			supportedLocales = data.supportedLocales ?? [];
			const fallbackTarget = supportedLocales.find((l) => l !== defaultSourceLocale) ?? supportedLocales[0] ?? '';
			if (!tmTargetLocale && fallbackTarget) tmTargetLocale = fallbackTarget;
			if (!exportTargetLocale && fallbackTarget) exportTargetLocale = fallbackTarget;
		} catch (e: any) {
			if (seq !== loadSeq) return;
			error = e?.message ?? 'Failed to load translation dashboard.';
		} finally {
			if (seq === loadSeq) loading = false;
		}
	}

	async function loadJobs() {
		error = '';
		try {
			const data = await request('GET', '/api/admin/translation/jobs');
			jobs = data.items ?? [];
		} catch (e: any) {
			error = e?.message ?? 'Failed to load translation jobs.';
		}
	}

	async function loadTmAndGlossary() {
		error = '';
		try {
			const tmParams = new URLSearchParams();
			if (tmSearch.trim()) tmParams.set('search', tmSearch.trim());
			const [tmData, gData] = await Promise.all([
				request('GET', `/api/admin/translation/tm?${tmParams}`),
				request('GET', '/api/admin/translation/glossary'),
			]);
			tmEntries = tmData.items ?? [];
			glossaryTerms = gData.items ?? [];
		} catch (e: any) {
			error = e?.message ?? 'Failed to load TM/glossary.';
		}
	}

	async function runDriftScan() {
		loading = true;
		notice = '';
		error = '';
		try {
			const data = await request('POST', '/api/admin/translation/drift/scan');
			notice = `Scanned ${data.scannedObjects} objects and updated ${data.updatedStates} locale states.`;
			await loadDashboard();
		} catch (e: any) {
			error = e?.message ?? 'Drift scan failed.';
		} finally {
			loading = false;
		}
	}

	async function runAiDraft(item: DriftItem) {
		notice = '';
		error = '';
		try {
			const data = await request('POST', '/api/admin/translation/ai-draft', {
				objectType: item.objectType,
				objectId: item.objectId,
				sourceLocale: item.sourceLocale,
				targetLocale: item.locale,
				submitForReview: true,
			});
			notice = `Drafted ${data.totalApplied} units (${data.tmApplied} TM, ${data.aiTranslated} AI)${data.submittedForReview ? ' and submitted for review' : ''}.`;
			await loadDashboard();
		} catch (e: any) {
			error = e?.message ?? 'AI draft failed.';
		}
	}

	async function addTmEntry() {
		if (!tmSourceText.trim() || !tmTargetText.trim() || !tmTargetLocale.trim()) return;
		error = '';
		try {
			await request('POST', '/api/admin/translation/tm', {
				sourceLocale: defaultSourceLocale,
				targetLocale: tmTargetLocale,
				sourceText: tmSourceText,
				targetText: tmTargetText,
			});
			tmSourceText = '';
			tmTargetText = '';
			await loadTmAndGlossary();
		} catch (e: any) {
			error = e?.message ?? 'Failed to save TM entry.';
		}
	}

	async function deleteTm(id: number) {
		error = '';
		try {
			await request('DELETE', `/api/admin/translation/tm/${id}`);
			await loadTmAndGlossary();
		} catch (e: any) {
			error = e?.message ?? 'Failed to delete TM entry.';
		}
	}

	async function lookupTm() {
		if (!tmLookupText.trim() || !tmTargetLocale.trim()) return;
		error = '';
		try {
			const data = await request('POST', '/api/admin/translation/tm/lookup', {
				sourceLocale: defaultSourceLocale,
				targetLocale: tmTargetLocale,
				text: tmLookupText,
			});
			tmLookupResults = data.matches ?? [];
		} catch (e: any) {
			error = e?.message ?? 'TM lookup failed.';
		}
	}

	async function addGlossaryTerm() {
		if (!glossarySource.trim()) return;
		error = '';
		try {
			await request('POST', '/api/admin/translation/glossary', {
				sourceLocale: defaultSourceLocale,
				targetLocale: glossaryDnt ? '' : tmTargetLocale,
				sourceTerm: glossarySource,
				targetTerm: glossaryDnt ? null : glossaryTarget,
				doNotTranslate: glossaryDnt,
			});
			glossarySource = '';
			glossaryTarget = '';
			glossaryDnt = false;
			await loadTmAndGlossary();
		} catch (e: any) {
			error = e?.message ?? 'Failed to save glossary term.';
		}
	}

	async function deleteGlossary(id: number) {
		error = '';
		try {
			await request('DELETE', `/api/admin/translation/glossary/${id}`);
			await loadTmAndGlossary();
		} catch (e: any) {
			error = e?.message ?? 'Failed to delete glossary term.';
		}
	}

	async function runExport() {
		error = '';
		exportResult = '';
		const objects = items
			.filter((i) => !exportTargetLocale || i.locale === exportTargetLocale)
			.map((i) => ({ objectType: i.objectType, objectId: i.objectId }));
		if (objects.length === 0) {
			error = 'No matching objects available to export.';
			return;
		}
		try {
			const data = await request('POST', '/api/admin/translation/export', {
				sourceLocale: defaultSourceLocale,
				targetLocale: exportTargetLocale,
				format: exportFormat,
				objects,
			});
			exportResult = data.content ?? '';
			notice = `Exported ${data.unitCount} units across ${data.itemCount} items.`;
		} catch (e: any) {
			error = e?.message ?? 'Export failed.';
		}
	}

	async function runImport(dryRun: boolean) {
		error = '';
		notice = '';
		try {
			const data = await request('POST', '/api/admin/translation/import', {
				format: importFormat,
				content: importContent,
				dryRun,
				submitForReview: !dryRun,
			});
			importPreview = data;
			if (!dryRun) {
				notice = `Imported ${data.appliedUnits} units across ${data.appliedItems} objects into draft storage.`;
				await loadDashboard();
			}
		} catch (e: any) {
			error = e?.message ?? 'Import failed.';
		}
	}

	async function saveConnector() {
		error = '';
		notice = '';
		try {
			const config: Record<string, any> = {};
			if (connectorEndpoint.trim()) config.endpoint = connectorEndpoint.trim();
			if (connectorKey === 'deepl' && connectorSecretRef.trim()) config.apiKeySecretRef = connectorSecretRef.trim();
			if (connectorKey === 'crowdin' && connectorSecretRef.trim()) config.tokenSecretRef = connectorSecretRef.trim();
			await request('PUT', `/api/admin/translation/connectors/${encodeURIComponent(connectorKey)}`, {
				connectedAccountId: Number(connectorAccountId || 0),
				enabled: connectorEnabled,
				config,
			});
			notice = `Saved ${connectorKey} connector binding.`;
		} catch (e: any) {
			error = e?.message ?? 'Failed to save connector binding.';
		}
	}

	async function testConnector(key: string) {
		connectorTestMsg = '';
		try {
			const data = await request('POST', `/api/admin/translation/connectors/${encodeURIComponent(key)}/test`);
			connectorTestMsg = `${data.ok ? 'OK' : 'Failed'}: ${data.message}`;
		} catch (e: any) {
			connectorTestMsg = `Error: ${e?.message ?? 'Test failed.'}`;
		}
	}

	onMount(() => {
		loadDashboard();
		loadTmAndGlossary();
	});
</script>

<div class="iikiti-translation-manager">
	<header class="tm-header">
		<div>
			<h1>Translation Management</h1>
			<p class="tm-subtitle">
				Locale coverage, drift detection, Translation Memory, XLIFF 2.1 exchange, AI-assisted drafts, and TMS/MT connectors.
			</p>
		</div>
		<button type="button" class="btn-primary" onclick={runDriftScan} disabled={loading}>
			{loading ? 'Scanning…' : 'Scan Drift'}
		</button>
	</header>

	{#if error}
		<div class="alert alert-error" role="alert">{error}</div>
	{/if}
	{#if notice}
		<div class="alert alert-ok" role="status">{notice}</div>
	{/if}

	<div class="tm-tabs" role="tablist" aria-label="Translation sections">
		<button role="tab" aria-selected={activeTab === 'coverage'} class:active={activeTab === 'coverage'} onclick={() => (activeTab = 'coverage')}>Coverage & Drift</button>
		<button role="tab" aria-selected={activeTab === 'jobs'} class:active={activeTab === 'jobs'} onclick={() => { activeTab = 'jobs'; loadJobs(); }}>Jobs</button>
		<button role="tab" aria-selected={activeTab === 'tm'} class:active={activeTab === 'tm'} onclick={() => { activeTab = 'tm'; loadTmAndGlossary(); }}>TM & Glossary</button>
		<button role="tab" aria-selected={activeTab === 'exchange'} class:active={activeTab === 'exchange'} onclick={() => (activeTab = 'exchange')}>XLIFF 2.1 / JSON</button>
		<button role="tab" aria-selected={activeTab === 'connectors'} class:active={activeTab === 'connectors'} onclick={() => (activeTab = 'connectors')}>Connectors & AI</button>
	</div>

	{#if activeTab === 'coverage'}
		<section class="kpi-grid">
			{#each locales as loc}
				<div class="kpi-card">
					<div class="kpi-locale">{loc.locale}</div>
					<div class="kpi-pct">{loc.avgCoveragePct}%</div>
					<div class="kpi-meta">
						<span>{loc.current} current</span>
						<span class="drifted">{loc.drifted} drifted</span>
						<span>{loc.missing} missing</span>
					</div>
				</div>
			{:else}
				<p class="muted">No translation states indexed yet. Click "Scan Drift" to populate coverage metrics.</p>
			{/each}
		</section>

		<div class="filters">
			<select bind:value={filterLocale} onchange={loadDashboard} aria-label="Filter by locale">
				<option value="">All locales</option>
				{#each supportedLocales as l}
					<option value={l}>{l}</option>
				{/each}
			</select>
			<select bind:value={filterStatus} onchange={loadDashboard} aria-label="Filter by status">
				<option value="">All statuses</option>
				<option value="drifted">Drifted</option>
				<option value="missing">Missing</option>
				<option value="draft">Draft</option>
				<option value="in_review">In Review</option>
				<option value="current">Current</option>
			</select>
		</div>

		<table class="data-table">
			<thead>
				<tr>
					<th>Object</th>
					<th>Locale Pair</th>
					<th>Status</th>
					<th>Coverage</th>
					<th>Origin</th>
					<th>Actions</th>
				</tr>
			</thead>
			<tbody>
				{#each items as item}
					<tr>
						<td>{item.objectType} #{item.objectId}</td>
						<td>{item.sourceLocale} → {item.locale}</td>
						<td><span class="badge badge-{item.status}">{item.status}</span></td>
						<td>{item.translatedUnits}/{item.totalUnits} ({item.coveragePct}%)</td>
						<td>{item.aiGenerated ? 'AI draft' : 'Human'}</td>
						<td>
							{#if aiAvailable}
								<button type="button" class="btn-sm" onclick={() => runAiDraft(item)}>AI Draft → Review</button>
							{/if}
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{:else if activeTab === 'jobs'}
		<section>
			<h2>Translation Jobs</h2>
			<table class="data-table">
				<thead>
					<tr>
						<th>ID</th>
						<th>Target</th>
						<th>Locales</th>
						<th>Provider</th>
						<th>Status</th>
						<th>Error</th>
					</tr>
				</thead>
				<tbody>
					{#each jobs as j}
						<tr>
							<td>#{j.id}</td>
							<td>{j.sourceObjectType} #{j.sourceObjectId}</td>
							<td>{j.sourceLocale} → {j.targetLocale}</td>
							<td>{j.providerKey ?? '—'}</td>
							<td><span class="badge">{j.status}</span></td>
							<td class="muted">{j.error ?? ''}</td>
						</tr>
					{:else}
						<tr><td colspan="6" class="muted">No translation jobs found.</td></tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else if activeTab === 'tm'}
		<section class="split">
			<div>
				<h2>Translation Memory</h2>
				<div class="inline-form">
					<input type="text" placeholder="Search TM…" bind:value={tmSearch} />
					<button type="button" class="btn-sm" onclick={loadTmAndGlossary}>Search</button>
				</div>
				<div class="inline-form">
					<input type="text" placeholder="Fuzzy test phrase…" bind:value={tmLookupText} />
					<button type="button" class="btn-sm" onclick={lookupTm}>Test Lookup</button>
				</div>
				{#if tmLookupResults.length}
					<ul class="simple-list">
						{#each tmLookupResults as m}
							<li>{Math.round(m.similarity * 100)}% {m.exact ? '[exact]' : '[fuzzy]'}: <strong>{m.sourceText}</strong> → {m.targetText}</li>
						{/each}
					</ul>
				{/if}
				<div class="inline-form">
					<input type="text" placeholder="Source phrase" bind:value={tmSourceText} />
					<input type="text" placeholder="Target phrase" bind:value={tmTargetText} />
					<input type="text" placeholder="Target locale" bind:value={tmTargetLocale} style="width: 6.5rem" />
					<button type="button" class="btn-primary" onclick={addTmEntry}>Save</button>
				</div>
				<ul class="simple-list">
					{#each tmEntries as e}
						<li>
							<strong>{e.sourceText}</strong> → {e.targetText}
							<span class="muted">({e.sourceLocale}→{e.targetLocale}, {e.origin})</span>
							{#if e.siteId > 0}
								<button type="button" class="btn-sm" onclick={() => deleteTm(e.id)}>Delete</button>
							{/if}
						</li>
					{/each}
				</ul>
			</div>
			<div>
				<h2>Glossary & Do-Not-Translate</h2>
				<div class="inline-form">
					<input type="text" placeholder="Source term" bind:value={glossarySource} />
					<input type="text" placeholder="Preferred target" bind:value={glossaryTarget} disabled={glossaryDnt} />
					<label><input type="checkbox" bind:checked={glossaryDnt} /> DNT</label>
					<button type="button" class="btn-primary" onclick={addGlossaryTerm}>Save</button>
				</div>
				<ul class="simple-list">
					{#each glossaryTerms as t}
						<li>
							<strong>{t.sourceTerm}</strong> {t.doNotTranslate ? '[DNT]' : `→ ${t.targetTerm ?? ''}`}
							{#if t.siteId > 0}
								<button type="button" class="btn-sm" onclick={() => deleteGlossary(t.id)}>Delete</button>
							{/if}
						</li>
					{/each}
				</ul>
			</div>
		</section>
	{:else if activeTab === 'exchange'}
		<section class="split">
			<div>
				<h2>Export XLIFF 2.1 / JSON</h2>
				<div class="filters">
					<select bind:value={exportFormat}>
						<option value="xliff21">XLIFF 2.1</option>
						<option value="json">JSON Envelope v1</option>
					</select>
					<input type="text" bind:value={exportTargetLocale} placeholder="Target locale" style="width:7rem" />
					<button type="button" class="btn-primary" onclick={runExport}>Export Visible Items</button>
				</div>
				{#if exportResult}
					<textarea rows="10" readonly value={exportResult} style="width:100%;font-family:monospace;"></textarea>
				{/if}
			</div>
			<div>
				<h2>Import XLIFF 2.1 / JSON</h2>
				<p class="muted">Imports write strictly to target-locale draft storage and validate placeholders and DNT terms.</p>
				<div class="filters">
					<select bind:value={importFormat}>
						<option value="xliff21">XLIFF 2.1</option>
						<option value="json">JSON Envelope v1</option>
					</select>
					<button type="button" onclick={() => runImport(true)}>Dry-Run Preview</button>
					<button type="button" class="btn-primary" onclick={() => runImport(false)}>Apply to Drafts</button>
				</div>
				<textarea rows="10" bind:value={importContent} placeholder="Paste XLIFF 2.1 XML or JSON translation package here…" style="width:100%;font-family:monospace;"></textarea>
				{#if importPreview}
					<pre class="preview-box">{JSON.stringify(importPreview, null, 2)}</pre>
				{/if}
			</div>
		</section>
	{:else if activeTab === 'connectors'}
		<section>
			<h2>AI Draft Translation</h2>
			<p class="muted">
				Status: <strong>{aiAvailable ? 'Available' : 'Unavailable (enable iikiti-ai-authoring or check intranet mode)'}</strong>.
				Note: <code>iikiti-translation</code> is site-scoped, while AI provider credentials are managed at application level in <code>iikiti-ai-authoring</code>.
			</p>
			<h2>Registered TMS / MT Connectors</h2>
			<ul class="simple-list">
				{#each connectors as c}
					<li>
						<strong>{c.label}</strong> ({c.key}) —
						{c.supportsAsyncWebhook ? 'Webhook + polling' : 'Direct MT'} ·
						{c.supportsGlossarySync ? 'Glossary sync' : 'No glossary sync'}
						<button type="button" class="btn-sm" onclick={() => testConnector(c.key)}>Test Connection</button>
					</li>
				{:else}
					<li class="muted">Enable <code>iikiti-translation-deepl</code> or <code>iikiti-translation-crowdin</code> to connect external translation providers.</li>
				{/each}
			</ul>
			{#if connectorTestMsg}<p class="muted">{connectorTestMsg}</p>{/if}

			<h3>Configure Binding</h3>
			<div class="inline-form">
				<select bind:value={connectorKey}>
					<option value="deepl">DeepL</option>
					<option value="crowdin">Crowdin</option>
				</select>
				<input type="number" placeholder="ConnectedAccount ID" bind:value={connectorAccountId} style="width:10rem" />
				<input type="text" placeholder="Secret Ref (e.g. deepl_api_key)" bind:value={connectorSecretRef} />
				<input type="text" placeholder="HTTPS endpoint (optional)" bind:value={connectorEndpoint} />
				<label><input type="checkbox" bind:checked={connectorEnabled} /> Enabled</label>
				<button type="button" class="btn-primary" onclick={saveConnector}>Save Binding</button>
			</div>
		</section>
	{/if}
</div>

<style>
	.iikiti-translation-manager { padding: 1.5rem; display: flex; flex-direction: column; gap: 1rem; }
	.tm-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; }
	.tm-subtitle, .muted { color: var(--iikiti-text-muted, #64748b); font-size: 0.9rem; }
	.tm-tabs { display: flex; gap: 0.5rem; border-bottom: 1px solid var(--iikiti-border, #e2e8f0); padding-bottom: 0.5rem; }
	.tm-tabs button { padding: 0.45rem 0.9rem; border: 1px solid transparent; background: transparent; border-radius: 6px; cursor: pointer; }
	.tm-tabs button.active { background: var(--iikiti-surface-alt, #f1f5f9); border-color: var(--iikiti-border, #cbd5e1); font-weight: 600; }
	.kpi-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 0.75rem; }
	.kpi-card { border: 1px solid var(--iikiti-border, #e2e8f0); border-radius: 8px; padding: 0.9rem; background: var(--iikiti-surface, #fff); }
	.kpi-locale { font-weight: 600; font-size: 0.95rem; }
	.kpi-pct { font-size: 1.75rem; font-weight: 700; margin: 0.2rem 0; }
	.kpi-meta { display: flex; flex-wrap: wrap; gap: 0.5rem; font-size: 0.8rem; color: var(--iikiti-text-muted, #64748b); }
	.kpi-meta .drifted { color: #b45309; font-weight: 600; }
	.filters, .inline-form { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; margin-bottom: 0.5rem; }
	.data-table { width: 100%; border-collapse: collapse; }
	.data-table th, .data-table td { text-align: left; padding: 0.55rem; border-bottom: 1px solid var(--iikiti-border, #e2e8f0); }
	.badge { display: inline-block; padding: 0.15rem 0.5rem; border-radius: 999px; font-size: 0.75rem; font-weight: 600; background: #e2e8f0; }
	.badge-drifted { background: #fef3c7; color: #92400e; }
	.badge-current { background: #dcfce7; color: #166534; }
	.badge-missing { background: #fee2e2; color: #991b1b; }
	.split { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 1.25rem; }
	.simple-list { list-style: none; padding: 0; margin: 0.75rem 0 0; display: flex; flex-direction: column; gap: 0.4rem; }
	.btn-primary { padding: 0.45rem 0.9rem; border-radius: 6px; border: 0; background: #2563eb; color: #fff; cursor: pointer; font-weight: 600; }
	.btn-sm { padding: 0.25rem 0.6rem; border-radius: 4px; border: 1px solid #cbd5e1; background: var(--iikiti-surface, #fff); cursor: pointer; font-size: 0.8rem; }
	.alert { padding: 0.65rem 0.9rem; border-radius: 6px; font-size: 0.9rem; }
	.alert-error { background: #fee2e2; color: #991b1b; }
	.alert-ok { background: #dcfce7; color: #166534; }
	.preview-box { background: #0f172a; color: #e2e8f0; padding: 0.75rem; border-radius: 6px; overflow-x: auto; font-size: 0.8rem; }
</style>
