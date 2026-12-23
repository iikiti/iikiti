<script lang="ts">
	import { onMount } from 'svelte';
	import { PipelineLinkCard } from '@iikiti/admin';

	interface ApiClientLike {
		siteHost?: string;
		get: (path: string) => Promise<any>;
		post: (path: string, body?: unknown) => Promise<any>;
		put: (path: string, body?: unknown) => Promise<any>;
		delete: (path: string) => Promise<any>;
		getSites?: () => Promise<any>;
	}

	interface GeoRule {
		id?: number;
		name: string;
		enabled: boolean;
		priority: number;
		matchCountries: string[];
		matchRegions: string[];
		matchContinents: string[];
		matchEu: boolean | null;
		negateGeo: boolean;
		pathPattern: string;
		pathMatchType: 'prefix' | 'exact';
		actionType: 'redirect' | 'suggest' | 'block';
		targetUrl: string | null;
		statusCode: number;
		suggestedLocale: string | null;
		suggestedCurrency: string | null;
		bannerMessage: string | null;
		preserveQueryString: boolean;
	}

	interface Props {
		api?: ApiClientLike;
	}

	let { api }: Props = $props();

	const TABS = [
		{ id: 'status', label: 'Resolver & MMDB' },
		{ id: 'rules', label: 'Routing Rules' },
		{ id: 'suggestions', label: 'Suggestions' },
		{ id: 'simulator', label: 'Simulator' },
	] as const;

	const ALL_HEADER_PROVIDERS = ['cloudflare', 'cloudfront', 'fastly', 'generic'];

	let activeTab = $state<(typeof TABS)[number]['id']>('status');
	let resolvedSiteId = $state<number | null>(null);
	let canEditAppSettings = $state(false);
	let error = $state<string | null>(null);
	let savedMessage = $state<string | null>(null);
	let busy = $state(false);
	let confirmDeleteId = $state<number | null>(null);

	let appSettings = $state({
		mmdbPath: '',
		providerOrder: 'mmdb_first',
		headerPriority: [] as string[],
	});
	let dbStatus = $state<{
		configured: boolean;
		readable: boolean;
		path: string | null;
		databaseType: string | null;
		buildEpoch: number | null;
		ipVersion: number | null;
		error: string | null;
	} | null>(null);

	let siteSettings = $state({
		serverRoutingEnabled: false,
		bannerEnabled: false,
		bannerMessage: '',
		countryLocaleMap: {} as Record<string, string>,
		countryCurrencyMap: {} as Record<string, string>,
		excludedPaths: [] as string[],
	});
	let localeMapText = $state('');
	let currencyMapText = $state('');
	let excludedPathsText = $state('');

	let rules = $state<GeoRule[]>([]);
	let editingRule = $state<GeoRule | null>(null);
	let ruleCountriesText = $state('');
	let ruleRegionsText = $state('');
	let ruleContinentsText = $state('');

	let simIp = $state('8.8.8.8');
	let simPath = $state('/');
	let simHeaderName = $state('CF-IPCountry');
	let simHeaderValue = $state('');
	let simResult = $state<Record<string, unknown> | null>(null);

	function mapToText(map: Record<string, string>): string {
		return Object.entries(map)
			.map(([k, v]) => `${k}=${v}`)
			.join('\n');
	}

	function textToMap(text: string): Record<string, string> {
		const out: Record<string, string> = {};
		for (const line of text.split('\n')) {
			const idx = line.indexOf('=');
			if (idx <= 0) continue;
			const k = line.slice(0, idx).trim().toUpperCase();
			const v = line.slice(idx + 1).trim();
			if (k && v) out[k] = v;
		}
		return out;
	}

	function switchTab(id: (typeof TABS)[number]['id']): void {
		activeTab = id;
		savedMessage = null;
		error = null;
	}

	function handleTabKeydown(event: KeyboardEvent, index: number): void {
		let next = index;
		if (event.key === 'ArrowRight') next = (index + 1) % TABS.length;
		else if (event.key === 'ArrowLeft') next = (index - 1 + TABS.length) % TABS.length;
		else if (event.key === 'Home') next = 0;
		else if (event.key === 'End') next = TABS.length - 1;
		else return;
		event.preventDefault();
		const nextId = TABS[next].id;
		switchTab(nextId);
		document.getElementById(`geo-tab-${nextId}`)?.focus();
	}

	async function resolveActiveSiteId(): Promise<number | null> {
		if (!api) return null;
		const sitesRes = typeof api.getSites === 'function' ? await api.getSites() : await api.get('/api/admin/sites');
		const list: Array<{ id?: number; domain?: string; host?: string }> = Array.isArray(sitesRes)
			? sitesRes
			: (sitesRes?.member ?? sitesRes?.items ?? sitesRes?.sites ?? []);
		const host = (api.siteHost ?? (typeof window !== 'undefined' ? window.location.host : '')).toLowerCase();
		const match = list.find((s) => (s.domain ?? s.host ?? '').toLowerCase() === host);
		return match?.id ?? list[0]?.id ?? null;
	}

	async function loadAll(): Promise<void> {
		if (!api) return;
		busy = true;
		error = null;
		try {
			const siteId = await resolveActiveSiteId();
			resolvedSiteId = siteId;

			const requests: Array<Promise<unknown>> = [api.get('/api/admin/geo-routing/settings')];
			if (siteId !== null) {
				requests.push(
					api.get(`/api/site/${siteId}/geo-routing/settings`),
					api.get(`/api/site/${siteId}/geo-routing/rules`),
				);
			}

			const results = await Promise.allSettled(requests);
			const appResult = results[0];
			if (appResult.status === 'fulfilled') {
				canEditAppSettings = true;
				const val = appResult.value as { settings?: typeof appSettings; database?: typeof dbStatus };
				if (val.settings) {
					appSettings = {
						mmdbPath: val.settings.mmdbPath ?? '',
						providerOrder: val.settings.providerOrder ?? 'mmdb_first',
						headerPriority: Array.isArray(val.settings.headerPriority) ? val.settings.headerPriority : [],
					};
				}
				dbStatus = val.database ?? null;
			} else {
				canEditAppSettings = false;
			}

			if (siteId !== null) {
				const siteResult = results[1];
				const rulesResult = results[2];
				if (siteResult.status === 'fulfilled') {
					const val = siteResult.value as { settings?: typeof siteSettings };
					if (val.settings) {
						siteSettings = val.settings;
						localeMapText = mapToText(val.settings.countryLocaleMap ?? {});
						currencyMapText = mapToText(val.settings.countryCurrencyMap ?? {});
						excludedPathsText = (val.settings.excludedPaths ?? []).join('\n');
					}
				} else {
					error = 'Failed to load site geo-routing settings.';
				}
				if (rulesResult.status === 'fulfilled') {
					const val = rulesResult.value as { items?: GeoRule[] };
					rules = val.items ?? [];
				}
			}
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load GeoIP configuration.';
		} finally {
			busy = false;
		}
	}

	async function saveAppSettings(): Promise<void> {
		if (!api || !canEditAppSettings) return;
		busy = true;
		error = null;
		savedMessage = null;
		try {
			const res = (await api.put('/api/admin/geo-routing/settings', {
				mmdbPath: appSettings.mmdbPath.trim() || null,
				providerOrder: appSettings.providerOrder,
				headerPriority: appSettings.headerPriority,
			})) as { settings?: typeof appSettings; database?: typeof dbStatus };
			if (res.database) dbStatus = res.database;
			savedMessage = 'Application GeoIP resolver settings saved.';
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to save application settings.';
		} finally {
			busy = false;
		}
	}

	async function saveSiteSettings(): Promise<void> {
		if (!api || resolvedSiteId === null) return;
		busy = true;
		error = null;
		savedMessage = null;
		try {
			await api.put(`/api/site/${resolvedSiteId}/geo-routing/settings`, {
				...siteSettings,
				countryLocaleMap: textToMap(localeMapText),
				countryCurrencyMap: textToMap(currencyMapText),
				excludedPaths: excludedPathsText
					.split('\n')
					.map((l) => l.trim())
					.filter((l) => l.startsWith('/')),
			});
			savedMessage = 'Site geo-routing settings saved.';
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to save site settings.';
		} finally {
			busy = false;
		}
	}

	function startNewRule(): void {
		savedMessage = null;
		error = null;
		editingRule = {
			name: '',
			enabled: true,
			priority: 100,
			matchCountries: [],
			matchRegions: [],
			matchContinents: [],
			matchEu: null,
			negateGeo: false,
			pathPattern: '/',
			pathMatchType: 'prefix',
			actionType: 'suggest',
			targetUrl: null,
			statusCode: 302,
			suggestedLocale: null,
			suggestedCurrency: null,
			bannerMessage: null,
			preserveQueryString: true,
		};
		ruleCountriesText = '';
		ruleRegionsText = '';
		ruleContinentsText = '';
	}

	function startEditRule(rule: GeoRule): void {
		savedMessage = null;
		error = null;
		editingRule = { ...rule };
		ruleCountriesText = (rule.matchCountries ?? []).join(', ');
		ruleRegionsText = (rule.matchRegions ?? []).join(', ');
		ruleContinentsText = (rule.matchContinents ?? []).join(', ');
	}

	async function saveRule(): Promise<void> {
		if (!api || resolvedSiteId === null || !editingRule) return;
		busy = true;
		error = null;
		savedMessage = null;
		const splitList = (v: string): string[] =>
			v
				.split(',')
				.map((s) => s.trim().toUpperCase())
				.filter(Boolean);

		const body = {
			...editingRule,
			matchCountries: splitList(ruleCountriesText),
			matchRegions: splitList(ruleRegionsText),
			matchContinents: splitList(ruleContinentsText),
		};

		try {
			if (editingRule.id) {
				const updated = (await api.put(`/api/site/${resolvedSiteId}/geo-routing/rules/${editingRule.id}`, body)) as GeoRule;
				rules = rules.map((r) => (r.id === updated.id ? updated : r));
				savedMessage = 'Routing rule updated.';
			} else {
				const created = (await api.post(`/api/site/${resolvedSiteId}/geo-routing/rules`, body)) as GeoRule;
				rules = [...rules, created].sort((a, b) => a.priority - b.priority);
				savedMessage = 'Routing rule created.';
			}
			editingRule = null;
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to save routing rule.';
		} finally {
			busy = false;
		}
	}

	async function deleteRule(id: number): Promise<void> {
		if (!api || resolvedSiteId === null) return;
		busy = true;
		error = null;
		savedMessage = null;
		try {
			await api.delete(`/api/site/${resolvedSiteId}/geo-routing/rules/${id}`);
			rules = rules.filter((r) => r.id !== id);
			confirmDeleteId = null;
			savedMessage = 'Routing rule deleted.';
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to delete rule.';
		} finally {
			busy = false;
		}
	}

	async function runSimulator(): Promise<void> {
		if (!api || resolvedSiteId === null) return;
		busy = true;
		error = null;
		savedMessage = null;
		try {
			const headers: Record<string, string> = {};
			if (simHeaderValue.trim()) {
				headers[simHeaderName] = simHeaderValue.trim().toUpperCase();
			}
			simResult = (await api.post(`/api/site/${resolvedSiteId}/geo-routing/test`, {
				ip: simIp,
				path: simPath,
				headers,
			})) as Record<string, unknown>;
		} catch (e) {
			error = e instanceof Error ? e.message : 'Simulation failed.';
		} finally {
			busy = false;
		}
	}

	function toggleHeaderProvider(provider: string): void {
		if (appSettings.headerPriority.includes(provider)) {
			appSettings.headerPriority = appSettings.headerPriority.filter((p) => p !== provider);
		} else {
			appSettings.headerPriority = [...appSettings.headerPriority, provider];
		}
	}

	onMount(() => {
		void loadAll();
	});
</script>

<div class="geo-routing-dashboard" aria-busy={busy}>
	<header class="geo-header">
		<div>
			<h1>GeoIP &amp; Edge Geo-Routing</h1>
			<p>Privacy-safe visitor country/region resolution, routing rules, currency/locale suggestions, and live simulator.</p>
		</div>
		<PipelineLinkCard contextType="geo_routing" contextId={String(resolvedSiteId ?? 0)} />
	</header>

	<nav role="tablist" aria-label="GeoIP sections">
		{#each TABS as tab, idx (tab.id)}
			<button
				type="button"
				role="tab"
				id={`geo-tab-${tab.id}`}
				aria-controls={`geo-panel-${tab.id}`}
				aria-selected={activeTab === tab.id}
				tabindex={activeTab === tab.id ? 0 : -1}
				onclick={() => switchTab(tab.id)}
				onkeydown={(e) => handleTabKeydown(e, idx)}
			>
				{tab.label}{#if tab.id === 'rules'} ({rules.length}){/if}
			</button>
		{/each}
	</nav>

	{#if error}
		<div role="alert" class="geo-error">{error}</div>
	{/if}
	{#if savedMessage}
		<div role="status" class="geo-success">{savedMessage}</div>
	{/if}

	{#if activeTab === 'status'}
		<section role="tabpanel" id="geo-panel-status" aria-labelledby="geo-tab-status">
			<h2>Resolver Configuration</h2>
			{#if !canEditAppSettings}
				<p class="geo-muted">Application-level MMDB and proxy settings require global administrator access.</p>
			{:else}
				<form onsubmit={(e) => { e.preventDefault(); void saveAppSettings(); }}>
					<label>
						Provider Order
						<select bind:value={appSettings.providerOrder}>
							<option value="mmdb_first">MMDB first, then trusted headers</option>
							<option value="headers_first">Trusted headers first, then MMDB</option>
							<option value="mmdb_only">MMDB only</option>
							<option value="headers_only">Trusted headers only</option>
						</select>
					</label>
					<label>
						Local MMDB Path (inside <code>var/geoip/</code>)
						<input type="text" bind:value={appSettings.mmdbPath} placeholder="/srv/www/.../var/geoip/GeoLite2-Country.mmdb" />
					</label>
					<fieldset>
						<legend>Trusted Edge Header Providers (opt-in only)</legend>
						{#each ALL_HEADER_PROVIDERS as provider (provider)}
							<label class="geo-inline">
								<input
									type="checkbox"
									checked={appSettings.headerPriority.includes(provider)}
									onchange={() => toggleHeaderProvider(provider)}
								/>
								{provider}
							</label>
						{/each}
					</fieldset>
					<button type="submit" disabled={busy}>Save Resolver Settings</button>
				</form>

				{#if dbStatus}
					<h3>MMDB Database Status</h3>
					<dl class="geo-dl">
						<dt>Configured</dt><dd>{dbStatus.configured ? 'Yes' : 'No'}</dd>
						<dt>Readable</dt><dd>{dbStatus.readable ? 'Yes' : 'No'}</dd>
						<dt>File</dt><dd>{dbStatus.path ?? '(none)'}</dd>
						<dt>Type</dt><dd>{dbStatus.databaseType ?? '(n/a)'}</dd>
						<dt>IP Version</dt><dd>{dbStatus.ipVersion ? `IPv${dbStatus.ipVersion}` : '(n/a)'}</dd>
						<dt>Build Time</dt><dd>{dbStatus.buildEpoch ? new Date(dbStatus.buildEpoch * 1000).toISOString() : '(n/a)'}</dd>
						{#if dbStatus.error}
							<dt>Error</dt><dd class="geo-error">{dbStatus.error}</dd>
						{/if}
					</dl>
				{/if}
			{/if}
		</section>
	{:else if activeTab === 'rules'}
		<section role="tabpanel" id="geo-panel-rules" aria-labelledby="geo-tab-rules">
			<div class="geo-toolbar">
				<h2>Site Routing Rules</h2>
				<button type="button" disabled={busy || resolvedSiteId === null} onclick={startNewRule}>Add Rule</button>
			</div>

			{#if editingRule}
				<form class="geo-card" onsubmit={(e) => { e.preventDefault(); void saveRule(); }}>
					<h3>{editingRule.id ? 'Edit Rule' : 'New Rule'}</h3>
					<label>Name <input type="text" required bind:value={editingRule.name} /></label>
					<label class="geo-inline"><input type="checkbox" bind:checked={editingRule.enabled} /> Enabled</label>
					<label>Priority <input type="number" bind:value={editingRule.priority} /></label>
					<label>Action
						<select bind:value={editingRule.actionType}>
							<option value="suggest">Suggest (banner)</option>
							<option value="redirect">Redirect (302/307)</option>
							<option value="block">Block (403/451)</option>
						</select>
					</label>
					<label>Countries (CSV, e.g. US, CA) <input type="text" bind:value={ruleCountriesText} /></label>
					<label>Regions (CSV, e.g. CA-ON, US-CA) <input type="text" bind:value={ruleRegionsText} /></label>
					<label>Continents (CSV, e.g. EU, NA) <input type="text" bind:value={ruleContinentsText} /></label>
					<label class="geo-inline"><input type="checkbox" bind:checked={editingRule.negateGeo} /> Negate geo match</label>
					<label>Path Pattern <input type="text" bind:value={editingRule.pathPattern} /></label>
					<label>Path Match
						<select bind:value={editingRule.pathMatchType}>
							<option value="prefix">Prefix</option>
							<option value="exact">Exact</option>
						</select>
					</label>
					{#if editingRule.actionType === 'redirect'}
						<label>Target URL <input type="text" bind:value={editingRule.targetUrl} placeholder="/ca or https://..." /></label>
						<label>Status Code
							<select bind:value={editingRule.statusCode}>
								<option value={302}>302 Found</option>
								<option value={307}>307 Temporary Redirect</option>
							</select>
						</label>
					{:else if editingRule.actionType === 'block'}
						<label>Status Code
							<select bind:value={editingRule.statusCode}>
								<option value={451}>451 Unavailable For Legal Reasons</option>
								<option value={403}>403 Forbidden</option>
							</select>
						</label>
					{:else}
						<label>Suggested Locale <input type="text" bind:value={editingRule.suggestedLocale} placeholder="fr-CA" /></label>
						<label>Suggested Currency <input type="text" maxlength="3" bind:value={editingRule.suggestedCurrency} placeholder="CAD" /></label>
						<label>Banner Message <input type="text" bind:value={editingRule.bannerMessage} /></label>
					{/if}
					<div class="geo-actions">
						<button type="submit" disabled={busy}>Save Rule</button>
						<button type="button" onclick={() => (editingRule = null)}>Cancel</button>
					</div>
				</form>
			{/if}

			{#if rules.length === 0}
				<p>No geo-routing rules configured for this site.</p>
			{:else}
				<table>
					<thead>
						<tr>
							<th>Priority</th>
							<th>Name</th>
							<th>Action</th>
							<th>Geo</th>
							<th>Path</th>
							<th>Enabled</th>
							<th>Actions</th>
						</tr>
					</thead>
					<tbody>
						{#each rules as rule (rule.id)}
							<tr>
								<td>{rule.priority}</td>
								<td>{rule.name}</td>
								<td>{rule.actionType}</td>
								<td>{[...(rule.matchCountries ?? []), ...(rule.matchRegions ?? []), ...(rule.matchContinents ?? [])].join(', ') || (rule.matchEu === true ? 'EU' : 'Any')}</td>
								<td><code>{rule.pathPattern}</code></td>
								<td>{rule.enabled ? 'Yes' : 'No'}</td>
								<td class="geo-actions">
									<button type="button" disabled={busy} aria-label={`Edit rule ${rule.name}`} onclick={() => startEditRule(rule)}>Edit</button>
									{#if confirmDeleteId === rule.id}
										<button type="button" disabled={busy} aria-label={`Confirm delete rule ${rule.name}`} onclick={() => rule.id && deleteRule(rule.id)}>Confirm</button>
										<button type="button" onclick={() => (confirmDeleteId = null)}>Cancel</button>
									{:else}
										<button type="button" disabled={busy} aria-label={`Delete rule ${rule.name}`} onclick={() => (confirmDeleteId = rule.id ?? null)}>Delete</button>
									{/if}
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			{/if}
		</section>
	{:else if activeTab === 'suggestions'}
		<section role="tabpanel" id="geo-panel-suggestions" aria-labelledby="geo-tab-suggestions">
			<h2>Storefront Suggestions &amp; Banner</h2>
			<form onsubmit={(e) => { e.preventDefault(); void saveSiteSettings(); }}>
				<label class="geo-inline">
					<input type="checkbox" bind:checked={siteSettings.serverRoutingEnabled} />
					Enable server-side redirect/block rules (marks matching pages uncacheable)
				</label>
				<label class="geo-inline">
					<input type="checkbox" bind:checked={siteSettings.bannerEnabled} />
					Enable edge-cache-safe client-side suggestion banner
				</label>
				<label>
					Banner Message
					<input type="text" maxlength="500" bind:value={siteSettings.bannerMessage} />
				</label>
				<label>
					Country → Locale Map (one per line, e.g. <code>CA=en-CA</code>)
					<textarea rows="4" bind:value={localeMapText}></textarea>
				</label>
				<label>
					Country → Currency Map (one per line, e.g. <code>CA=CAD</code>)
					<textarea rows="4" bind:value={currencyMapText}></textarea>
				</label>
				<label>
					Excluded Paths (one prefix per line, e.g. <code>/legal</code>)
					<textarea rows="3" bind:value={excludedPathsText}></textarea>
				</label>
				<button type="submit" disabled={busy || resolvedSiteId === null}>Save Settings</button>
			</form>
		</section>
	{:else}
		<section role="tabpanel" id="geo-panel-simulator" aria-labelledby="geo-tab-simulator">
			<h2>Live Geo Simulator</h2>
			<form onsubmit={(e) => { e.preventDefault(); void runSimulator(); }}>
				<label>IP Address <input type="text" bind:value={simIp} /></label>
				<label>Path <input type="text" bind:value={simPath} /></label>
				<label>Simulated Edge Header
					<select bind:value={simHeaderName}>
						<option value="CF-IPCountry">CF-IPCountry</option>
						<option value="CloudFront-Viewer-Country">CloudFront-Viewer-Country</option>
						<option value="Fastly-Geo-Country">Fastly-Geo-Country</option>
						<option value="X-Geo-Country">X-Geo-Country</option>
					</select>
				</label>
				<label>Header Value (optional, e.g. CA) <input type="text" maxlength="2" bind:value={simHeaderValue} /></label>
				<button type="submit" disabled={busy || resolvedSiteId === null}>Run Test</button>
			</form>
			{#if simResult}
				<pre>{JSON.stringify(simResult, null, 2)}</pre>
			{/if}
		</section>
	{/if}
</div>

<style>
	.geo-routing-dashboard {
		display: flex;
		flex-direction: column;
		gap: 1rem;
		color: var(--color-text, inherit);
	}
	.geo-header,
	.geo-toolbar,
	.geo-actions {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 0.5rem;
		flex-wrap: wrap;
	}
	nav[role='tablist'] {
		display: flex;
		gap: 0.5rem;
		border-bottom: 1px solid var(--color-border, #e5e7eb);
		padding-bottom: 0.5rem;
	}
	label {
		display: block;
		margin-bottom: 0.75rem;
	}
	label.geo-inline {
		display: flex;
		align-items: center;
		gap: 0.5rem;
	}
	.geo-card {
		padding: 1rem;
		border: 1px solid var(--color-border, #e5e7eb);
		border-radius: 0.5rem;
		margin-bottom: 1rem;
	}
	.geo-dl {
		display: grid;
		grid-template-columns: max-content 1fr;
		gap: 0.25rem 1rem;
	}
	.geo-muted {
		color: var(--color-text-muted, #6b7280);
	}
	.geo-error {
		color: var(--color-danger, #ef4444);
	}
	.geo-success {
		color: var(--color-success, #22c55e);
	}
</style>
