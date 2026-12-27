<script lang="ts">
	import { onMount } from 'svelte';

	type ApiClientLike = {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: any) => Promise<any>;
		put: (path: string, body?: any) => Promise<any>;
		delete: (path: string) => Promise<any>;
	};

	let { api }: { api: ApiClientLike } = $props();

	const SUB_TABS = ['style-guide', 'glossary', 'regulatory', 'overrides'] as const;
	type SubTabId = (typeof SUB_TABS)[number];

	let subTab = $state<SubTabId>('style-guide');
	let busy = $state(false);
	let loaded = $state(false);
	let message = $state('');
	let error = $state('');
	let confirmDeleteTermId = $state<number | null>(null);
	let confirmDeleteRuleId = $state<number | null>(null);

	// Style guide state
	let sgLocale = $state('');
	let sgSummary = $state('');
	let sgAudience = $state('');
	let sgFormality = $state('neutral');
	let sgReadingLevel = $state<string>('');
	let sgMaxSentence = $state<string>('');
	let sgMaxExcl = $state<string>('');
	let sgPassiveMax = $state<string>('');
	let sgNoAllCaps = $state(false);
	let sgTraits = $state('');
	let sgDos = $state('');
	let sgDonts = $state('');

	// Glossary state
	let glossary = $state<Array<Record<string, any>>>([]);
	let newPhrase = $state('');
	let newReplacement = $state('');
	let newRuleType = $state('banned');
	let newSeverity = $state('warning');
	let newCategory = $state('terminology');
	let newRationale = $state('');

	// Regulatory rules state
	let regRules = $state<Array<Record<string, any>>>([]);
	let regName = $state('');
	let regKind = $state('prohibited_claim');
	let regSeverity = $state('error');
	let regPathPrefix = $state('');
	let regTriggers = $state('');
	let regDisclaimer = $state('');
	let regRationale = $state('');

	// Overrides state
	let overrides = $state<Array<Record<string, any>>>([]);

	function applyStyleGuide(item: Record<string, any> | null) {
		sgSummary = item?.brandVoiceSummary ?? '';
		sgAudience = item?.targetAudience ?? '';
		sgFormality = item?.formality ?? 'neutral';
		sgReadingLevel = item?.readingLevelTarget != null ? String(item.readingLevelTarget) : '';
		sgMaxSentence = item?.maxSentenceWords != null ? String(item.maxSentenceWords) : '';
		sgMaxExcl = item?.maxExclamationPer100Words != null ? String(item.maxExclamationPer100Words) : '';
		sgPassiveMax = item?.passiveVoiceMaxPct != null ? String(item.passiveVoiceMaxPct) : '';
		sgNoAllCaps = !!item?.disallowAllCaps;
		sgTraits = Array.isArray(item?.toneTraits) ? item.toneTraits.join(', ') : '';
		sgDos = Array.isArray(item?.dosList) ? item.dosList.join('\n') : '';
		sgDonts = Array.isArray(item?.dontsList) ? item.dontsList.join('\n') : '';
	}

	async function loadAll() {
		busy = true;
		error = '';
		try {
			const [sg, gl, rr, ov] = await Promise.all([
				api.get(`/api/admin/content-health/style-guide?locale=${encodeURIComponent(sgLocale.trim())}`),
				api.get('/api/admin/content-health/glossary'),
				api.get('/api/admin/content-health/regulatory-rules'),
				api.get('/api/admin/content-health/compliance-overrides'),
			]);
			applyStyleGuide(sg?.item ?? null);
			glossary = gl?.items ?? [];
			regRules = rr?.items ?? [];
			overrides = ov?.items ?? [];
		} catch (e: any) {
			error = e?.message || 'Failed to load Brand & Compliance configuration.';
		} finally {
			busy = false;
			loaded = true;
		}
	}

	async function loadStyleGuideForLocale() {
		busy = true;
		error = '';
		message = '';
		try {
			const sg = await api.get(`/api/admin/content-health/style-guide?locale=${encodeURIComponent(sgLocale.trim())}`);
			applyStyleGuide(sg?.item ?? null);
			message = sg?.item ? `Loaded style guide for "${sgLocale.trim() || 'default'}".` : `No saved style guide for "${sgLocale.trim() || 'default'}" yet.`;
		} catch (e: any) {
			error = e?.message || 'Failed to load style guide.';
		} finally {
			busy = false;
		}
	}

	async function saveStyleGuide(e: SubmitEvent) {
		e.preventDefault();
		busy = true;
		error = '';
		message = '';
		const body = {
			locale: sgLocale.trim(),
			brandVoiceSummary: sgSummary,
			targetAudience: sgAudience,
			formality: sgFormality,
			readingLevelTarget: sgReadingLevel ? Number(sgReadingLevel) : null,
			maxSentenceWords: sgMaxSentence ? Number(sgMaxSentence) : null,
			maxExclamationPer100Words: sgMaxExcl ? Number(sgMaxExcl) : null,
			passiveVoiceMaxPct: sgPassiveMax ? Number(sgPassiveMax) : null,
			disallowAllCaps: sgNoAllCaps,
			toneTraits: sgTraits.split(',').map((s) => s.trim()).filter(Boolean),
			dosList: sgDos.split('\n').map((s) => s.trim()).filter(Boolean),
			dontsList: sgDonts.split('\n').map((s) => s.trim()).filter(Boolean),
			enabled: true,
		};
		try {
			await api.put('/api/admin/content-health/style-guide', body);
			message = 'Style guide saved.';
		} catch (err: any) {
			error = err?.message || 'Failed to save style guide.';
		} finally {
			busy = false;
		}
	}

	async function addGlossaryTerm(e: SubmitEvent) {
		e.preventDefault();
		if (!newPhrase.trim()) return;
		busy = true;
		error = '';
		message = '';
		try {
			await api.post('/api/admin/content-health/glossary', {
				phrase: newPhrase.trim(),
				preferredReplacement: newReplacement.trim() || null,
				ruleType: newRuleType,
				severity: newSeverity,
				category: newCategory,
				rationale: newRationale.trim(),
			});
			newPhrase = '';
			newReplacement = '';
			newRationale = '';
			message = 'Glossary term added.';
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to add glossary term.';
		} finally {
			busy = false;
		}
	}

	async function deleteGlossaryTerm(id: number) {
		busy = true;
		error = '';
		message = '';
		confirmDeleteTermId = null;
		try {
			await api.delete(`/api/admin/content-health/glossary/${id}`);
			message = 'Glossary term deleted.';
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to delete term.';
		} finally {
			busy = false;
		}
	}

	async function addRegRule(e: SubmitEvent) {
		e.preventDefault();
		if (!regName.trim()) return;
		busy = true;
		error = '';
		message = '';
		try {
			await api.post('/api/admin/content-health/regulatory-rules', {
				name: regName.trim(),
				ruleKind: regKind,
				severity: regSeverity,
				pathPrefix: regPathPrefix.trim() || null,
				triggerPhrases: regTriggers.split('\n').map((s) => s.trim()).filter(Boolean),
				requiredDisclaimerText: regKind === 'required_disclaimer' ? regDisclaimer.trim() : null,
				rationale: regRationale.trim(),
			});
			regName = '';
			regPathPrefix = '';
			regTriggers = '';
			regDisclaimer = '';
			regRationale = '';
			message = 'Regulatory rule added.';
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to add regulatory rule.';
		} finally {
			busy = false;
		}
	}

	async function deleteRegRule(id: number) {
		busy = true;
		error = '';
		message = '';
		confirmDeleteRuleId = null;
		try {
			await api.delete(`/api/admin/content-health/regulatory-rules/${id}`);
			message = 'Regulatory rule deleted.';
			await loadAll();
		} catch (err: any) {
			error = err?.message || 'Failed to delete rule.';
		} finally {
			busy = false;
		}
	}

	function handleSubTabKeydown(e: KeyboardEvent, idx: number) {
		let next: SubTabId | null = null;
		if (e.key === 'ArrowRight') next = SUB_TABS[(idx + 1) % SUB_TABS.length];
		else if (e.key === 'ArrowLeft') next = SUB_TABS[(idx - 1 + SUB_TABS.length) % SUB_TABS.length];
		else if (e.key === 'Home') next = SUB_TABS[0];
		else if (e.key === 'End') next = SUB_TABS[SUB_TABS.length - 1];
		if (next) {
			e.preventDefault();
			subTab = next;
			document.getElementById(`bc-subtab-${next}`)?.focus();
		}
	}

	onMount(loadAll);
</script>

<div class="space-y-4" aria-busy={busy}>
	<div class="flex flex-wrap gap-2 border-b pb-2" role="tablist" aria-label="Brand and compliance sections">
		<button id="bc-subtab-style-guide" role="tab" type="button" aria-selected={subTab === 'style-guide'} aria-controls="bc-panel-style-guide" tabindex={subTab === 'style-guide' ? 0 : -1} class="admin-tab {subTab === 'style-guide' ? 'active' : ''}" onclick={() => subTab = 'style-guide'} onkeydown={(e) => handleSubTabKeydown(e, 0)}>Style Guide</button>
		<button id="bc-subtab-glossary" role="tab" type="button" aria-selected={subTab === 'glossary'} aria-controls="bc-panel-glossary" tabindex={subTab === 'glossary' ? 0 : -1} class="admin-tab {subTab === 'glossary' ? 'active' : ''}" onclick={() => subTab = 'glossary'} onkeydown={(e) => handleSubTabKeydown(e, 1)}>Glossary ({glossary.length})</button>
		<button id="bc-subtab-regulatory" role="tab" type="button" aria-selected={subTab === 'regulatory'} aria-controls="bc-panel-regulatory" tabindex={subTab === 'regulatory' ? 0 : -1} class="admin-tab {subTab === 'regulatory' ? 'active' : ''}" onclick={() => subTab = 'regulatory'} onkeydown={(e) => handleSubTabKeydown(e, 2)}>Regulatory &amp; PII ({regRules.length})</button>
		<button id="bc-subtab-overrides" role="tab" type="button" aria-selected={subTab === 'overrides'} aria-controls="bc-panel-overrides" tabindex={subTab === 'overrides' ? 0 : -1} class="admin-tab {subTab === 'overrides' ? 'active' : ''}" onclick={() => subTab = 'overrides'} onkeydown={(e) => handleSubTabKeydown(e, 3)}>Override Log ({overrides.length})</button>
	</div>

	{#if error}<p role="alert" class="text-sm px-3 py-2 rounded border border-danger text-danger">{error}</p>{/if}
	{#if message}<p role="status" aria-live="polite" class="text-sm px-3 py-2 rounded border">{message}</p>{/if}

	{#if !loaded && busy}
		<p role="status" class="text-sm opacity-75">Loading Brand &amp; Compliance configuration…</p>
	{:else if subTab === 'style-guide'}
		<div id="bc-panel-style-guide" role="tabpanel" aria-labelledby="bc-subtab-style-guide">
			<form class="space-y-3 max-w-3xl" onsubmit={saveStyleGuide}>
				<div class="flex flex-wrap items-end gap-2">
					<div>
						<label for="bc-sg-locale" class="block text-xs mb-1">Locale (blank = site default)</label>
						<input id="bc-sg-locale" type="text" class="admin-input" bind:value={sgLocale} placeholder="en-US" />
					</div>
					<button type="button" class="admin-btn" disabled={busy} onclick={loadStyleGuideForLocale}>Load locale</button>
				</div>
				<div class="grid grid-cols-1 md:grid-cols-2 gap-3">
					<div>
						<label for="bc-sg-formality" class="block text-xs mb-1">Formality</label>
						<select id="bc-sg-formality" class="admin-input w-full" bind:value={sgFormality}>
							<option value="formal">Formal</option>
							<option value="neutral">Neutral</option>
							<option value="conversational">Conversational</option>
						</select>
					</div>
					<div>
						<label for="bc-sg-audience" class="block text-xs mb-1">Target Audience</label>
						<input id="bc-sg-audience" type="text" class="admin-input w-full" bind:value={sgAudience} />
					</div>
				</div>
				<div>
					<label for="bc-sg-summary" class="block text-xs mb-1">Brand Voice Summary</label>
					<textarea id="bc-sg-summary" class="admin-input w-full" rows="3" bind:value={sgSummary}></textarea>
				</div>
				<div>
					<label for="bc-sg-traits" class="block text-xs mb-1">Tone Traits (comma-separated)</label>
					<input id="bc-sg-traits" type="text" class="admin-input w-full" bind:value={sgTraits} placeholder="clear, empathetic, authoritative" />
				</div>
				<div class="grid grid-cols-2 md:grid-cols-4 gap-3">
					<div>
						<label for="bc-sg-grade" class="block text-xs mb-1">Reading Level (Grade)</label>
						<input id="bc-sg-grade" type="number" min="1" max="18" class="admin-input w-full" bind:value={sgReadingLevel} />
					</div>
					<div>
						<label for="bc-sg-sentence" class="block text-xs mb-1">Max Sentence Words</label>
						<input id="bc-sg-sentence" type="number" min="5" max="120" class="admin-input w-full" bind:value={sgMaxSentence} />
					</div>
					<div>
						<label for="bc-sg-excl" class="block text-xs mb-1">Max ! per 100 Words</label>
						<input id="bc-sg-excl" type="number" min="0" max="50" class="admin-input w-full" bind:value={sgMaxExcl} />
					</div>
					<div>
						<label for="bc-sg-passive" class="block text-xs mb-1">Max Passive Voice %</label>
						<input id="bc-sg-passive" type="number" min="0" max="100" class="admin-input w-full" bind:value={sgPassiveMax} />
					</div>
				</div>
				<label class="inline-flex items-center gap-2 text-sm">
					<input type="checkbox" bind:checked={sgNoAllCaps} /> Discourage ALL-CAPS emphasis
				</label>
				<div>
					<label for="bc-sg-dos" class="block text-xs mb-1">Do's (one per line)</label>
					<textarea id="bc-sg-dos" class="admin-input w-full" rows="3" bind:value={sgDos}></textarea>
				</div>
				<div>
					<label for="bc-sg-donts" class="block text-xs mb-1">Don'ts (one per line)</label>
					<textarea id="bc-sg-donts" class="admin-input w-full" rows="3" bind:value={sgDonts}></textarea>
				</div>
				<button type="submit" class="admin-btn admin-btn-primary" disabled={busy}>Save Style Guide</button>
			</form>
		</div>
	{:else if subTab === 'glossary'}
		<div id="bc-panel-glossary" role="tabpanel" aria-labelledby="bc-subtab-glossary" class="space-y-4">
			<form class="flex flex-wrap items-end gap-2" onsubmit={addGlossaryTerm}>
				<div>
					<label for="bc-gl-phrase" class="block text-xs mb-1">Phrase</label>
					<input id="bc-gl-phrase" type="text" class="admin-input" bind:value={newPhrase} required />
				</div>
				<div>
					<label for="bc-gl-replacement" class="block text-xs mb-1">Preferred replacement</label>
					<input id="bc-gl-replacement" type="text" class="admin-input" bind:value={newReplacement} />
				</div>
				<div>
					<label for="bc-gl-rule-type" class="block text-xs mb-1">Rule type</label>
					<select id="bc-gl-rule-type" class="admin-input" bind:value={newRuleType}>
						<option value="banned">Banned</option>
						<option value="preferred">Preferred</option>
						<option value="case_sensitive">Case-sensitive</option>
					</select>
				</div>
				<div>
					<label for="bc-gl-severity" class="block text-xs mb-1">Severity</label>
					<select id="bc-gl-severity" class="admin-input" bind:value={newSeverity}>
						<option value="warning">Warning</option>
						<option value="error">Error</option>
					</select>
				</div>
				<div>
					<label for="bc-gl-category" class="block text-xs mb-1">Category</label>
					<select id="bc-gl-category" class="admin-input" bind:value={newCategory}>
						<option value="terminology">Terminology</option>
						<option value="brand">Brand</option>
						<option value="inclusive">Inclusive</option>
						<option value="regulatory">Regulatory</option>
					</select>
				</div>
				<div>
					<label for="bc-gl-rationale" class="block text-xs mb-1">Rationale</label>
					<input id="bc-gl-rationale" type="text" class="admin-input" bind:value={newRationale} />
				</div>
				<button type="submit" class="admin-btn admin-btn-primary" disabled={busy}>Add Term</button>
			</form>
			{#if glossary.length === 0}
				<p class="text-sm opacity-75">No glossary terms configured yet.</p>
			{:else}
				<div class="overflow-x-auto">
					<table class="admin-table w-full text-sm">
						<thead><tr><th>Phrase</th><th>Replacement</th><th>Type</th><th>Severity</th><th>Category</th><th>Actions</th></tr></thead>
						<tbody>
							{#each glossary as term (term.id)}
								<tr>
									<td>{term.phrase}</td>
									<td>{term.preferredReplacement ?? '—'}</td>
									<td>{term.ruleType}</td>
									<td>{term.severity}</td>
									<td>{term.category}</td>
									<td>
										{#if confirmDeleteTermId === term.id}
											<span class="space-x-2">
												<button type="button" class="text-xs underline text-danger" disabled={busy} aria-label={`Confirm delete glossary term ${term.phrase}`} onclick={() => deleteGlossaryTerm(term.id)}>Confirm delete</button>
												<button type="button" class="text-xs underline" onclick={() => confirmDeleteTermId = null}>Cancel</button>
											</span>
										{:else}
											<button type="button" class="text-xs underline text-danger" disabled={busy} aria-label={`Delete glossary term ${term.phrase}`} onclick={() => confirmDeleteTermId = term.id}>Delete</button>
										{/if}
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}
		</div>
	{:else if subTab === 'regulatory'}
		<div id="bc-panel-regulatory" role="tabpanel" aria-labelledby="bc-subtab-regulatory" class="space-y-4">
			<form class="space-y-3 max-w-3xl" onsubmit={addRegRule}>
				<div class="grid grid-cols-1 md:grid-cols-4 gap-3">
					<div>
						<label for="bc-rr-name" class="block text-xs mb-1">Rule Name</label>
						<input id="bc-rr-name" type="text" class="admin-input w-full" bind:value={regName} required />
					</div>
					<div>
						<label for="bc-rr-kind" class="block text-xs mb-1">Kind</label>
						<select id="bc-rr-kind" class="admin-input w-full" bind:value={regKind}>
							<option value="prohibited_claim">Prohibited claim</option>
							<option value="required_disclaimer">Required disclaimer</option>
						</select>
					</div>
					<div>
						<label for="bc-rr-severity" class="block text-xs mb-1">Severity</label>
						<select id="bc-rr-severity" class="admin-input w-full" bind:value={regSeverity}>
							<option value="error">Error</option>
							<option value="warning">Warning</option>
						</select>
					</div>
					<div>
						<label for="bc-rr-prefix" class="block text-xs mb-1">Path Prefix</label>
						<input id="bc-rr-prefix" type="text" class="admin-input w-full" bind:value={regPathPrefix} placeholder="/products" />
					</div>
				</div>
				<div>
					<label for="bc-rr-triggers" class="block text-xs mb-1">Trigger Phrases (one per line; empty = always required for disclaimers)</label>
					<textarea id="bc-rr-triggers" class="admin-input w-full" rows="2" bind:value={regTriggers}></textarea>
				</div>
				{#if regKind === 'required_disclaimer'}
					<div>
						<label for="bc-rr-disclaimer" class="block text-xs mb-1">Required Disclaimer Text</label>
						<textarea id="bc-rr-disclaimer" class="admin-input w-full" rows="2" bind:value={regDisclaimer} required></textarea>
					</div>
				{/if}
				<div>
					<label for="bc-rr-rationale" class="block text-xs mb-1">Rationale</label>
					<input id="bc-rr-rationale" type="text" class="admin-input w-full" bind:value={regRationale} />
				</div>
				<button type="submit" class="admin-btn admin-btn-primary" disabled={busy}>Add Regulatory Rule</button>
			</form>
			{#if regRules.length === 0}
				<p class="text-sm opacity-75">No regulatory rules configured yet.</p>
			{:else}
				<div class="overflow-x-auto">
					<table class="admin-table w-full text-sm">
						<thead><tr><th>Name</th><th>Kind</th><th>Severity</th><th>Path Prefix</th><th>Actions</th></tr></thead>
						<tbody>
							{#each regRules as rule (rule.id)}
								<tr>
									<td>{rule.name}</td>
									<td>{rule.ruleKind}</td>
									<td>{rule.severity}</td>
									<td>{rule.pathPrefix ?? '*'}</td>
									<td>
										{#if confirmDeleteRuleId === rule.id}
											<span class="space-x-2">
												<button type="button" class="text-xs underline text-danger" disabled={busy} aria-label={`Confirm delete regulatory rule ${rule.name}`} onclick={() => deleteRegRule(rule.id)}>Confirm delete</button>
												<button type="button" class="text-xs underline" onclick={() => confirmDeleteRuleId = null}>Cancel</button>
											</span>
										{:else}
											<button type="button" class="text-xs underline text-danger" disabled={busy} aria-label={`Delete regulatory rule ${rule.name}`} onclick={() => confirmDeleteRuleId = rule.id}>Delete</button>
										{/if}
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}
		</div>
	{:else}
		<div id="bc-panel-overrides" role="tabpanel" aria-labelledby="bc-subtab-overrides">
			{#if overrides.length === 0}
				<p class="text-sm opacity-75">No compliance overrides recorded.</p>
			{:else}
				<div class="overflow-x-auto">
					<table class="admin-table w-full text-sm">
						<thead><tr><th>Target</th><th>Codes</th><th>Reason</th><th>Expires</th></tr></thead>
						<tbody>
							{#each overrides as ov (ov.id)}
								<tr>
									<td>{ov.objectType} #{ov.objectId}</td>
									<td>{(ov.overriddenCodes ?? []).join(', ')}</td>
									<td>{ov.reason}</td>
									<td>{ov.expiresAt}</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}
		</div>
	{/if}
</div>
