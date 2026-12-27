<script>
	import { onMount } from 'svelte';

	let { objectType, objectId, focusBlockId = null, onClose = () => {}, onSelectBlock = () => {} } = $props();

	let loading = $state(false);
	let saving = $state(false);
	let sourceLocale = $state('');
	let targetLocale = $state('');
	let supportedLocales = $state([]);
	let aiAvailable = $state(false);
	let canPublish = $state(false);
	let units = $state([]);
	let drafts = $state({});
	let version = $state(null);
	let message = $state('');
	let error = $state('');
	let warning = $state('');

	function apiBase() {
		return `/api/editor/translation/${encodeURIComponent(String(objectType))}/${Number(objectId)}`;
	}

	function headers() {
		const token = window.__IIKITI_AUTH_TOKEN__ ?? localStorage.getItem('auth_token') ?? '';
		const siteHost = localStorage.getItem('selected_site_host') ?? '';
		const h = { 'Content-Type': 'application/json' };
		if (token) h['X-AUTH-TOKEN'] = token;
		if (siteHost) h['X-SITE-HOST'] = siteHost;
		return h;
	}

	async function parseResponse(res) {
		const text = await res.text();
		let data = {};
		try {
			data = text ? JSON.parse(text) : {};
		} catch {
			data = { error: text || `HTTP ${res.status}` };
		}
		if (!res.ok) throw new Error(data.error ?? `HTTP ${res.status}`);
		return data;
	}

	function computeLiveDntViolations(unit, text) {
		const terms = unit.glossaryTerms ?? [];
		const missing = [];
		for (const t of terms) {
			if (!t.doNotTranslate) continue;
			const haystack = t.caseSensitive ? text : text.toLowerCase();
			const needle = t.caseSensitive ? t.sourceTerm : t.sourceTerm.toLowerCase();
			if (!haystack.includes(needle)) missing.push(t.sourceTerm);
		}
		return missing;
	}

	async function load() {
		loading = true;
		error = '';
		warning = '';
		try {
			const params = new URLSearchParams();
			if (sourceLocale) params.set('sourceLocale', sourceLocale);
			if (targetLocale) params.set('targetLocale', targetLocale);
			const res = await fetch(`${apiBase()}/side-by-side?${params}`, { headers: headers() });
			const data = await parseResponse(res);
			sourceLocale = data.sourceLocale ?? '';
			targetLocale = data.targetLocale ?? '';
			supportedLocales = data.supportedLocales ?? [];
			aiAvailable = Boolean(data.aiAvailable);
			canPublish = Boolean(data.canPublish);
			warning = data.warning ?? '';
			units = data.units ?? [];
			const next = {};
			for (const u of units) next[u.unitId] = u.targetText ?? '';
			drafts = next;
		} catch (e) {
			error = e?.message ?? 'Failed to load translation units.';
		} finally {
			loading = false;
		}
	}

	async function save(submitForReview = false, publish = false) {
		if (!targetLocale || targetLocale === sourceLocale) {
			error = 'Target locale must differ from source locale.';
			return;
		}
		saving = true;
		message = '';
		error = '';
		try {
			const res = await fetch(`${apiBase()}/save`, {
				method: 'POST',
				headers: headers(),
				body: JSON.stringify({
					sourceLocale,
					targetLocale,
					translations: drafts,
					submitForReview,
					publish,
					ifMatchVersion: version !== null ? String(version) : null,
				}),
			});
			const data = await parseResponse(res);
			if (data.version !== undefined && data.version !== null) version = data.version;
			message = data.published
				? 'Target locale published.'
				: data.submittedForReview
					? 'Saved draft and submitted for review.'
					: 'Target locale draft saved.';
		} catch (e) {
			error = e?.message ?? 'Save failed.';
		} finally {
			saving = false;
		}
	}

	async function runAiDraft(unitIds = null) {
		message = '';
		error = '';
		try {
			const res = await fetch(`${apiBase()}/ai-draft`, {
				method: 'POST',
				headers: headers(),
				body: JSON.stringify({ sourceLocale, targetLocale, unitIds, submitForReview: false }),
			});
			const data = await parseResponse(res);
			message = `AI draft applied (${data.tmApplied} TM, ${data.aiTranslated} AI). Review before publishing.`;
			await load();
		} catch (e) {
			error = e?.message ?? 'AI draft failed.';
		}
	}

	onMount(load);
</script>

<div class="iikiti-sbs-overlay" role="dialog" aria-label="Side-by-side translation editor">
	<div class="iikiti-sbs-drawer">
		<header class="sbs-header">
			<h2>Side-by-Side Translation</h2>
			<div class="sbs-locales">
				<select bind:value={sourceLocale} onchange={load}>
					{#each supportedLocales as l}<option value={l}>{l}</option>{/each}
				</select>
				<span>→</span>
				<select bind:value={targetLocale} onchange={load}>
					{#each supportedLocales as l}<option value={l}>{l}</option>{/each}
				</select>
				{#if aiAvailable}
					<button type="button" class="btn-ai" onclick={() => runAiDraft(null)}>AI Draft</button>
				{/if}
				<button type="button" class="btn-close" onclick={onClose}>Close</button>
			</div>
		</header>

		{#if error}<div class="sbs-alert err" role="alert">{error}</div>{/if}
		{#if warning}<div class="sbs-alert warn" role="status">{warning}</div>{/if}
		{#if message}<div class="sbs-alert ok" role="status">{message}</div>{/if}

		<div class="sbs-body">
			{#if loading}
				<p>Loading units…</p>
			{:else}
				{#each units as u}
					{@const liveDnt = computeLiveDntViolations(u, drafts[u.unitId] ?? '')}
					<div class="sbs-row" class:focused={focusBlockId && u.blockId === focusBlockId}>
						<div class="sbs-col">
							<div class="sbs-label-row">
								<button type="button" class="sbs-label" onclick={() => onSelectBlock(u.blockId)}>
									{u.label}
								</button>
								{#if aiAvailable}
									<button type="button" class="tm-chip" onclick={() => runAiDraft([u.unitId])}>AI</button>
								{/if}
							</div>
							<div class="sbs-source">{u.sourceText}</div>
							{#if u.tmMatches?.length}
								<div class="sbs-tm">
									{#each u.tmMatches as m}
										<button type="button" class="tm-chip" onclick={() => (drafts[u.unitId] = m.targetText)}>
											TM {Math.round(m.similarity * 100)}%: {m.targetText.slice(0, 48)}
										</button>
									{/each}
								</div>
							{/if}
						</div>
						<div class="sbs-col">
							<textarea rows="3" bind:value={drafts[u.unitId]}></textarea>
							{#if liveDnt.length}
								<div class="dnt-warn">Missing DNT term: {liveDnt.join(', ')}</div>
							{/if}
						</div>
					</div>
				{/each}
			{/if}
		</div>

		<footer class="sbs-footer">
			<button type="button" disabled={saving || !targetLocale || targetLocale === sourceLocale} onclick={() => save(false, false)}>Save Target Draft</button>
			<button type="button" disabled={saving || !targetLocale || targetLocale === sourceLocale} onclick={() => save(true, false)}>Save & Submit for Review</button>
			{#if canPublish}
				<button type="button" class="btn-primary" disabled={saving || !targetLocale || targetLocale === sourceLocale} onclick={() => save(false, true)}>Publish Target Locale</button>
			{/if}
		</footer>
	</div>
</div>

<style>
	.iikiti-sbs-overlay { position: fixed; inset: 0; background: rgba(15, 23, 42, 0.45); z-index: 9999; display: flex; justify-content: flex-end; }
	.iikiti-sbs-drawer { width: min(960px, 95vw); height: 100vh; background: var(--iikiti-surface, #fff); display: flex; flex-direction: column; box-shadow: -8px 0 24px rgba(0, 0, 0, 0.15); }
	.sbs-header { padding: 0.9rem 1.25rem; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; }
	.sbs-locales { display: flex; align-items: center; gap: 0.5rem; }
	.sbs-body { flex: 1; overflow-y: auto; padding: 1rem 1.25rem; display: flex; flex-direction: column; gap: 0.85rem; }
	.sbs-row { display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; border-bottom: 1px solid #f1f5f9; padding-bottom: 0.75rem; }
	.sbs-row.focused { background: #eff6ff; padding: 0.5rem; border-radius: 6px; }
	.sbs-label-row { display: flex; justify-content: space-between; align-items: center; }
	.sbs-label { background: none; border: 0; padding: 0; font-size: 0.78rem; font-weight: 600; color: #334155; cursor: pointer; text-align: left; }
	.sbs-source { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 0.5rem; font-size: 0.88rem; margin-top: 0.25rem; white-space: pre-wrap; }
	.sbs-col textarea { width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 0.5rem; font-size: 0.88rem; }
	.sbs-tm { display: flex; flex-wrap: wrap; gap: 0.35rem; margin-top: 0.35rem; }
	.tm-chip { font-size: 0.72rem; padding: 0.15rem 0.45rem; border-radius: 999px; border: 1px solid #93c5fd; background: #eff6ff; color: #1d4ed8; cursor: pointer; }
	.dnt-warn { color: #b45309; font-size: 0.75rem; margin-top: 0.2rem; }
	.sbs-footer { padding: 0.8rem 1.25rem; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 0.5rem; }
	.btn-primary { background: #2563eb; color: #fff; border: 0; border-radius: 6px; padding: 0.45rem 0.9rem; font-weight: 600; cursor: pointer; }
	.btn-ai { background: #7c3aed; color: #fff; border: 0; border-radius: 6px; padding: 0.35rem 0.7rem; cursor: pointer; }
	.btn-close { border: 1px solid #cbd5e1; background: #fff; border-radius: 6px; padding: 0.35rem 0.7rem; cursor: pointer; }
	.sbs-alert { margin: 0.5rem 1.25rem 0; padding: 0.5rem 0.75rem; border-radius: 6px; font-size: 0.85rem; }
	.sbs-alert.err { background: #fee2e2; color: #991b1b; }
	.sbs-alert.warn { background: #fef3c7; color: #92400e; }
	.sbs-alert.ok { background: #dcfce7; color: #166534; }
</style>
