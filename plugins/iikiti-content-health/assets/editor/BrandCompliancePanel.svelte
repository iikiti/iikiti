<script>
	import { onMount, onDestroy } from 'svelte';
	import { runBrandComplianceChecks } from './brandLint/engine.js';

	function getCfg() {
		return (typeof window !== 'undefined' ? window.iikiti?.config?.contentHealth?.brandCompliance : null) ?? { mode: 'off' };
	}

	let cfg = $state(getCfg());
	let report = $state({ findings: [], errorCount: 0, warningCount: 0, countsByCategory: { glossary: 0, pii: 0, regulatory: 0, tone: 0 }, hasPiiErrors: false });
	let aiToneResult = $state(null);
	let aiToneBusy = $state(false);
	let aiToneError = $state('');
	let unsubscribe = null;
	let debounceTimer = null;

	function refresh() {
		const w = typeof window !== 'undefined' ? window : null;
		const doc = w?.iikiti?.editor?.document;
		if (!doc) return;
		const ctx = doc.getContext?.() ?? {};
		const tree = doc.getTree?.() ?? {};
		cfg = getCfg();
		report = runBrandComplianceChecks(tree, cfg, {
			locale: ctx.contentLocale ?? '',
			contentType: ctx.contextType ?? 'page',
		});
		w?.iikiti?.editor?.blockBadges?.refresh?.();
	}

	function scheduleRefresh() {
		clearTimeout(debounceTimer);
		debounceTimer = setTimeout(refresh, 250);
	}

	onMount(() => {
		refresh();
		const doc = window.iikiti?.editor?.document;
		if (doc?.subscribeTree) {
			unsubscribe = doc.subscribeTree(() => scheduleRefresh());
		}
	});

	onDestroy(() => {
		clearTimeout(debounceTimer);
		if (typeof unsubscribe === 'function') unsubscribe();
	});

	function jumpToBlock(blockId) {
		if (!blockId) return;
		window.iikiti?.editor?.document?.select?.(blockId);
		const el = document.querySelector(`[data-block-id="${CSS.escape(blockId)}"]`);
		if (el && typeof el.scrollIntoView === 'function') {
			const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
			el.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
		}
	}

	function replaceInHtmlTextNodes(html, needle, replacement) {
		const parser = new DOMParser();
		const parsed = parser.parseFromString(html, 'text/html');
		const walker = parsed.createTreeWalker(parsed.body, NodeFilter.SHOW_TEXT);
		let node;
		while ((node = walker.nextNode())) {
			const value = node.nodeValue ?? '';
			const idx = value.indexOf(needle);
			if (idx !== -1) {
				node.nodeValue = value.slice(0, idx) + replacement + value.slice(idx + needle.length);
				break;
			}
		}
		return parsed.body.innerHTML;
	}

	function applyReplacement(finding) {
		if (!finding.blockId || !finding.matchedText || !finding.suggestion) return;
		const doc = window.iikiti?.editor?.document;
		if (!doc?.updateBlockContent) return;
		const tree = doc.getTree?.() ?? {};
		const findNode = (nodes) => {
			if (!Array.isArray(nodes)) return null;
			for (const n of nodes) {
				if (n?.id === finding.blockId) return n;
				const child = findNode(n?.children);
				if (child) return child;
			}
			return null;
		};
		let target = null;
		for (const nodes of Object.values(tree)) {
			target = findNode(nodes);
			if (target) break;
		}
		if (!target) return;
		const field = finding.field || 'content';
		const currentVal = target.content?.[field];
		if (typeof currentVal !== 'string') return;
		const nextVal = field === 'content'
			? replaceInHtmlTextNodes(currentVal, finding.matchedText, finding.suggestion)
			: currentVal.replace(finding.matchedText, () => finding.suggestion);
		doc.updateBlockContent(finding.blockId, { [field]: nextVal });
		scheduleRefresh();
	}

	function insertDisclaimer(finding) {
		if (!finding.suggestion) return;
		const doc = window.iikiti?.editor?.document;
		if (!doc?.insertBlock) return;
		const regionId = doc.getActiveRegion?.() || 'main';
		const tree = doc.getTree?.() ?? {};
		const regionNodes = Array.isArray(tree[regionId]) ? tree[regionId] : [];
		const p = document.createElement('p');
		p.className = 'compliance-disclaimer';
		p.textContent = finding.suggestion;
		const disclaimerHtml = p.outerHTML;

		// Respect RootContainerRule: insert inside the last root container, or create a container first.
		const lastContainer = [...regionNodes].reverse().find((n) => n?.type === 'container' && n?.id);
		if (lastContainer) {
			const childPos = Array.isArray(lastContainer.children) ? lastContainer.children.length : 0;
			doc.insertBlock(regionId, lastContainer.id, 'text', childPos, { content: disclaimerHtml });
		} else {
			const containerId = doc.insertBlock(regionId, null, 'container', regionNodes.length, {});
			if (containerId) {
				doc.insertBlock(regionId, containerId, 'text', 0, { content: disclaimerHtml });
			}
		}
		scheduleRefresh();
	}

	async function runAiToneCheck() {
		const doc = window.iikiti?.editor?.document;
		if (!doc?.getContext) return;
		aiToneBusy = true;
		aiToneError = '';
		aiToneResult = null;
		const ctx = doc.getContext();
		try {
			const res = await fetch(`${ctx.apiBase}/editor/content-health/tone-check`, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', ...(ctx.authHeaders ?? {}) },
				body: JSON.stringify({
					contextType: ctx.contextType,
					contextId: ctx.contextId,
					contentLocale: ctx.contentLocale,
				}),
			});
			const data = await res.json().catch(() => ({}));
			if (!res.ok) throw new Error(data.error || `Tone check failed (${res.status}).`);
			aiToneResult = data;
		} catch (e) {
			aiToneError = e instanceof Error ? e.message : 'Tone check failed.';
		} finally {
			aiToneBusy = false;
		}
	}
</script>

<div class="ik-bc-panel">
	<div class="ik-bc-header">
		<h3>Brand &amp; Compliance</h3>
		<button type="button" class="ik-bc-btn-link" onclick={refresh}>Refresh</button>
	</div>

	{#if cfg.mode === 'off'}
		<p class="ik-bc-muted">Brand compliance linting is disabled for this site.</p>
	{:else}
		<div class="ik-bc-pills">
			<span class="ik-bc-pill ik-bc-pill--pii">PII: {report.countsByCategory.pii ?? 0}</span>
			<span class="ik-bc-pill ik-bc-pill--reg">Regulatory: {report.countsByCategory.regulatory ?? 0}</span>
			<span class="ik-bc-pill ik-bc-pill--gloss">Glossary: {report.countsByCategory.glossary ?? 0}</span>
			<span class="ik-bc-pill ik-bc-pill--tone">Tone: {report.countsByCategory.tone ?? 0}</span>
		</div>

		{#if cfg.truncated}
			<p class="ik-bc-note">Site rules exceed inline preview limit; run pre-publish check for the authoritative server scan.</p>
		{/if}

		{#if report.findings.length === 0}
			<p class="ik-bc-pass" role="status" aria-live="polite">All inline brand, glossary, regulatory, and PII checks passed.</p>
		{:else}
			<ul class="ik-bc-list">
				{#each report.findings as finding, idx (`${finding.code}:${finding.blockId ?? 'doc'}:${idx}`)}
					<li class="ik-bc-item ik-bc-item--{finding.severity}">
						<div class="ik-bc-meta">
							<span class="ik-bc-cat">{finding.category.toUpperCase()}</span>
							<span class="ik-bc-sev">{finding.severity.toUpperCase()}</span>
						</div>
						<p class="ik-bc-msg">{finding.message}</p>
						{#if finding.matchedText}
							<code class="ik-bc-match">{finding.matchedText}</code>
						{/if}
						<div class="ik-bc-actions">
							{#if finding.blockId}
								<button
									type="button"
									class="ik-bc-btn-link"
									aria-label={`Jump to block for ${finding.message}`}
									onclick={() => jumpToBlock(finding.blockId)}
								>
									Jump to block
								</button>
							{/if}
							{#if finding.category === 'glossary' && finding.blockId && finding.matchedText && finding.suggestion}
								<button
									type="button"
									class="ik-bc-btn-sm"
									aria-label={`Apply replacement ${finding.suggestion}`}
									onclick={() => applyReplacement(finding)}
								>
									Apply replacement
								</button>
							{/if}
							{#if finding.code.startsWith('reg_disclaimer_missing_') && finding.suggestion}
								<button
									type="button"
									class="ik-bc-btn-sm"
									aria-label={`Insert disclaimer: ${finding.criterion ?? finding.message}`}
									onclick={() => insertDisclaimer(finding)}
								>
									Insert disclaimer
								</button>
							{/if}
						</div>
					</li>
				{/each}
			</ul>
		{/if}

		{#if cfg.aiToneAvailable}
			<div class="ik-bc-ai">
				<button type="button" class="ik-bc-btn-primary" disabled={aiToneBusy} onclick={runAiToneCheck}>
					{aiToneBusy ? 'Analyzing tone…' : 'Analyze Tone with AI'}
				</button>
				{#if aiToneError}
					<p class="ik-bc-error" role="alert">{aiToneError}</p>
				{/if}
				{#if aiToneResult}
					<div class="ik-bc-ai-result" role="status" aria-live="polite">
						<strong>Tone score: {aiToneResult.score}/100 ({aiToneResult.aligned ? 'Aligned' : 'Needs tuning'})</strong>
						<p>{aiToneResult.summary}</p>
						{#if aiToneResult.findings?.length}
							<ul>
								{#each aiToneResult.findings as f, fIdx (`${f.blockId ?? 'doc'}:${fIdx}`)}
									<li>
										<span>{f.issue}</span>
										{#if f.suggestion} <em>— {f.suggestion}</em>{/if}
										{#if f.blockId}
											<button
												type="button"
												class="ik-bc-btn-link"
												aria-label={`Jump to block for tone suggestion: ${f.issue}`}
												onclick={() => jumpToBlock(f.blockId)}
											>
												Jump
											</button>
										{/if}
									</li>
								{/each}
							</ul>
						{/if}
					</div>
				{/if}
			</div>
		{/if}
	{/if}
</div>

<style>
	.ik-bc-panel { padding: 0.75rem; display: flex; flex-direction: column; gap: 0.75rem; font-size: 0.85rem; color: var(--ik-panel-text, inherit); }
	.ik-bc-header { display: flex; align-items: center; justify-content: space-between; }
	.ik-bc-header h3 { margin: 0; font-size: 0.95rem; font-weight: 600; }
	.ik-bc-pills { display: flex; flex-wrap: wrap; gap: 0.35rem; }
	.ik-bc-pill { font-size: 0.72rem; font-weight: 600; padding: 0.15rem 0.5rem; border-radius: 999px; background: color-mix(in srgb, currentColor 12%, transparent); }
	.ik-bc-pass { color: var(--iikiti-success, #16a34a); margin: 0; font-weight: 500; }
	.ik-bc-muted, .ik-bc-note { opacity: 0.75; margin: 0; font-size: 0.78rem; }
	.ik-bc-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 0.55rem; }
	.ik-bc-item { padding: 0.55rem 0.65rem; border-radius: 6px; border: 1px solid var(--ik-panel-border, #e5e7eb); border-left-width: 3px; background: var(--ik-panel-bg, transparent); }
	.ik-bc-item--error { border-left-color: var(--iikiti-danger, #dc2626); }
	.ik-bc-item--warning { border-left-color: var(--iikiti-warning, #d97706); }
	.ik-bc-meta { display: flex; gap: 0.5rem; font-size: 0.68rem; font-weight: 700; opacity: 0.8; margin-bottom: 0.2rem; }
	.ik-bc-msg { margin: 0 0 0.25rem; }
	.ik-bc-match { font-size: 0.72rem; padding: 0.1rem 0.3rem; background: color-mix(in srgb, currentColor 10%, transparent); border-radius: 4px; display: inline-block; margin-bottom: 0.3rem; }
	.ik-bc-actions { display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap; }
	.ik-bc-btn-link { background: none; border: none; padding: 0; color: var(--ik-accent, #2563eb); font-size: 0.78rem; cursor: pointer; text-decoration: underline; }
	.ik-bc-btn-sm { padding: 0.2rem 0.45rem; font-size: 0.72rem; border-radius: 4px; border: 1px solid var(--ik-panel-border, #d1d5db); background: transparent; color: inherit; cursor: pointer; }
	.ik-bc-btn-primary { width: 100%; padding: 0.45rem 0.75rem; border-radius: 6px; border: none; background: var(--ik-accent, #2563eb); color: #fff; font-weight: 500; cursor: pointer; }
	.ik-bc-btn-primary:disabled { opacity: 0.6; cursor: not-allowed; }
	.ik-bc-btn-link:focus-visible, .ik-bc-btn-sm:focus-visible, .ik-bc-btn-primary:focus-visible { outline: 2px solid var(--ik-accent, #2563eb); outline-offset: 2px; }
	.ik-bc-ai { border-top: 1px solid var(--ik-panel-border, #e5e7eb); padding-top: 0.75rem; display: flex; flex-direction: column; gap: 0.5rem; }
	.ik-bc-ai-result { font-size: 0.8rem; background: color-mix(in srgb, var(--ik-accent, #2563eb) 10%, transparent); padding: 0.5rem; border-radius: 6px; }
	.ik-bc-error { color: var(--iikiti-danger, #dc2626); font-size: 0.78rem; margin: 0; }
</style>
