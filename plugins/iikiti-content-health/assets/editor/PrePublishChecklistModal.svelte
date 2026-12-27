<script>
	import { onMount, onDestroy } from 'svelte';

	let {
		findings = [],
		strict = false,
		mode = 'prepublish',
		canOverride = false,
		allowPiiOverride = false,
		onSelectBlock = () => {},
		onProceed = () => {},
		onCancel = () => {},
		onOverrideRecorded = () => {},
	} = $props();

	let dialogEl = $state(null);
	let closeBtnEl = $state(null);
	let previousFocus = null;
	let overrideReason = $state('');
	let overrideBusy = $state(false);
	let overrideMsg = $state('');
	let overrideError = $state('');
	let localOverridden = $state([]);

	const BRAND_CATEGORIES = ['glossary', 'regulatory', 'tone', 'pii'];

	const errors = $derived(findings.filter((f) => f.severity === 'error'));
	const warnings = $derived(findings.filter((f) => f.severity !== 'error'));
	const nonOverridableErrors = $derived(
		errors.filter((f) => {
			if (!f.category || !BRAND_CATEGORIES.includes(f.category)) return true; // WCAG errors are never overridable here
			if (f.category === 'pii' && !allowPiiOverride) return true;
			return false;
		})
	);
	const overridableCodes = $derived(
		[...new Set(errors
			.filter((f) => f.code && f.category && BRAND_CATEGORIES.includes(f.category) && (allowPiiOverride || f.category !== 'pii'))
			.map((f) => f.code))]
	);
	const uncoveredErrors = $derived(
		errors.filter((f) => !localOverridden.includes(f.code))
	);
	const blocked = $derived(strict && uncoveredErrors.length > 0);
	const showOverrideForm = $derived(blocked && canOverride && nonOverridableErrors.length === 0 && overridableCodes.length > 0);

	onMount(() => {
		previousFocus = document.activeElement;
		closeBtnEl?.focus();
	});

	onDestroy(() => {
		if (previousFocus && typeof previousFocus.focus === 'function') {
			previousFocus.focus();
		}
	});

	function handleKeydown(e) {
		if (e.key === 'Escape') {
			onCancel();
			return;
		}
		if (e.key === 'Tab' && dialogEl) {
			const focusable = dialogEl.querySelectorAll('button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])');
			if (focusable.length === 0) return;
			const first = focusable[0];
			const last = focusable[focusable.length - 1];
			if (e.shiftKey && document.activeElement === first) {
				e.preventDefault();
				last.focus();
			} else if (!e.shiftKey && document.activeElement === last) {
				e.preventDefault();
				first.focus();
			}
		}
	}

	async function submitOverride() {
		if (overrideReason.trim().length < 10) {
			overrideError = 'Please provide at least 10 characters explaining the override.';
			return;
		}
		overrideBusy = true;
		overrideError = '';
		overrideMsg = '';
		try {
			const doc = window.iikiti?.editor?.document;
			const ctx = doc?.getContext?.() ?? {};
			const res = await fetch(`${ctx.apiBase ?? '/api'}/admin/content-health/compliance-overrides`, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', ...(ctx.authHeaders ?? {}) },
				body: JSON.stringify({
					objectType: ctx.contextType ?? 'page',
					objectId: ctx.contextId ?? 0,
					contentLocale: ctx.contentLocale ?? '',
					overriddenCodes: overridableCodes,
					reason: overrideReason.trim(),
				}),
			});
			const data = await res.json().catch(() => ({}));
			if (!res.ok) throw new Error(data.error || `Override failed (${res.status}).`);
			localOverridden = [...new Set([...localOverridden, ...overridableCodes])];
			onOverrideRecorded(overridableCodes);
			overrideMsg = 'Audited compliance override recorded. You may now continue publishing.';
		} catch (e) {
			overrideError = e instanceof Error ? e.message : 'Override failed.';
		} finally {
			overrideBusy = false;
		}
	}
</script>

<svelte:window onkeydown={handleKeydown} />

<div class="iikiti-ch-backdrop" role="presentation" onclick={(e) => { if (e.target === e.currentTarget) onCancel(); }}>
	<div bind:this={dialogEl} class="iikiti-ch-modal" role="dialog" aria-modal="true" aria-labelledby="iikiti-ch-title">
		<header class="iikiti-ch-header">
			<h2 id="iikiti-ch-title">Content Health — WCAG &amp; Brand Compliance</h2>
			<button bind:this={closeBtnEl} type="button" class="iikiti-ch-close" aria-label="Close" onclick={onCancel}>×</button>
		</header>

		<div class="iikiti-ch-body">
			{#if findings.length === 0}
				<p class="iikiti-ch-pass" role="status">All WCAG 2.2 AA and Brand &amp; Regulatory compliance checks passed.</p>
			{:else}
				<div class="iikiti-ch-summary">
					<span class="iikiti-ch-pill iikiti-ch-pill--error">{errors.length} Error{errors.length === 1 ? '' : 's'}</span>
					<span class="iikiti-ch-pill iikiti-ch-pill--warn">{warnings.length} Warning{warnings.length === 1 ? '' : 's'}</span>
				</div>

				{#if blocked}
					<p class="iikiti-ch-strict-note" role="alert">Strict governance mode is enabled for this site. Resolve all errors before publishing.</p>
				{/if}

				{#if showOverrideForm}
					<div class="iikiti-ch-override">
						<label for="iikiti-ch-override-reason">Record audited override (reason, min 10 chars)</label>
						<textarea id="iikiti-ch-override-reason" rows="2" bind:value={overrideReason} disabled={overrideBusy}></textarea>
						{#if overrideError}<p class="iikiti-ch-strict-note" role="alert">{overrideError}</p>{/if}
						<button type="button" class="iikiti-ch-btn iikiti-ch-btn--secondary" disabled={overrideBusy} onclick={submitOverride}>
							{overrideBusy ? 'Saving…' : 'Record Override'}
						</button>
					</div>
				{/if}
				{#if overrideMsg}<p class="iikiti-ch-pass" role="status" aria-live="polite">{overrideMsg}</p>{/if}

				<ul class="iikiti-ch-list">
					{#each findings as finding, idx (`${finding.code ?? 'wcag'}:${finding.blockId ?? 'doc'}:${idx}`)}
						<li class="iikiti-ch-item iikiti-ch-item--{finding.severity}">
							<div class="iikiti-ch-item-meta">
								<span class="iikiti-ch-tag">{finding.severity.toUpperCase()}</span>
								{#if finding.criterion}
									<span class="iikiti-ch-criterion">{finding.category ? finding.category.toUpperCase() : 'WCAG'} {finding.criterion}</span>
								{/if}
							</div>
							<p class="iikiti-ch-msg">{finding.message}</p>
							{#if finding.blockId}
								<button
									type="button"
									class="iikiti-ch-jump"
									aria-label={`Jump to block for ${finding.message}`}
									onclick={() => onSelectBlock(finding.blockId)}
								>
									Jump to block
								</button>
							{/if}
						</li>
					{/each}
				</ul>
			{/if}
		</div>

		<footer class="iikiti-ch-footer">
			<button type="button" class="iikiti-ch-btn iikiti-ch-btn--secondary" onclick={onCancel}>
				{mode === 'prepublish' ? 'Fix Issues' : 'Close'}
			</button>
			{#if mode === 'prepublish' && !blocked}
				<button type="button" class="iikiti-ch-btn iikiti-ch-btn--primary" onclick={onProceed}>
					{uncoveredErrors.length > 0 ? 'Publish Anyway' : 'Continue Publishing'}
				</button>
			{/if}
		</footer>
	</div>
</div>

<style>
	.iikiti-ch-backdrop { position: fixed; inset: 0; background: rgba(0, 0, 0, 0.55); z-index: var(--iikiti-z-modal, 3500); display: flex; align-items: center; justify-content: center; padding: 1rem; }
	.iikiti-ch-modal { background: var(--ik-panel-bg, #fff); color: var(--ik-panel-text, #111827); border: 1px solid var(--ik-panel-border, #e5e7eb); border-radius: 10px; max-width: 560px; width: 100%; max-height: 80vh; display: flex; flex-direction: column; box-shadow: 0 20px 40px rgba(0, 0, 0, 0.25); }
	.iikiti-ch-header { display: flex; align-items: center; justify-content: space-between; padding: 0.9rem 1.1rem; border-bottom: 1px solid var(--ik-panel-border, #e5e7eb); }
	.iikiti-ch-header h2 { margin: 0; font-size: 1rem; font-weight: 600; }
	.iikiti-ch-close { background: none; border: none; font-size: 1.4rem; cursor: pointer; color: inherit; line-height: 1; }
	.iikiti-ch-body { padding: 1rem 1.1rem; overflow-y: auto; flex: 1; display: flex; flex-direction: column; gap: 0.75rem; }
	.iikiti-ch-pass { color: var(--iikiti-success, #16a34a); font-weight: 500; margin: 0; }
	.iikiti-ch-summary { display: flex; gap: 0.5rem; }
	.iikiti-ch-pill { font-size: 0.75rem; font-weight: 600; padding: 0.2rem 0.55rem; border-radius: 999px; }
	.iikiti-ch-pill--error { background: color-mix(in srgb, var(--iikiti-danger, #dc2626) 15%, transparent); color: var(--iikiti-danger, #dc2626); }
	.iikiti-ch-pill--warn { background: color-mix(in srgb, var(--iikiti-warning, #d97706) 15%, transparent); color: var(--iikiti-warning, #d97706); }
	.iikiti-ch-strict-note { font-size: 0.85rem; color: var(--iikiti-danger, #dc2626); margin: 0; }
	.iikiti-ch-override { display: flex; flex-direction: column; gap: 0.5rem; padding: 0.75rem; border-radius: 6px; border: 1px solid var(--ik-panel-border, #e5e7eb); background: color-mix(in srgb, currentColor 4%, transparent); }
	.iikiti-ch-override label { font-size: 0.82rem; font-weight: 500; }
	.iikiti-ch-override textarea { width: 100%; padding: 0.45rem; border-radius: 6px; border: 1px solid var(--ik-panel-border, #d1d5db); background: var(--ik-panel-bg, transparent); color: var(--ik-panel-text, inherit); font: inherit; resize: vertical; }
	.iikiti-ch-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 0.6rem; }
	.iikiti-ch-item { padding: 0.65rem 0.75rem; border-radius: 6px; border: 1px solid var(--ik-panel-border, #e5e7eb); }
	.iikiti-ch-item--error { border-left: 3px solid var(--iikiti-danger, #dc2626); }
	.iikiti-ch-item--warning { border-left: 3px solid var(--iikiti-warning, #d97706); }
	.iikiti-ch-item-meta { display: flex; gap: 0.5rem; font-size: 0.72rem; font-weight: 600; opacity: 0.8; margin-bottom: 0.25rem; }
	.iikiti-ch-msg { margin: 0 0 0.35rem; font-size: 0.88rem; }
	.iikiti-ch-jump { background: none; border: none; padding: 0; color: var(--ik-accent, #2563eb); font-size: 0.8rem; cursor: pointer; text-decoration: underline; }
	.iikiti-ch-footer { display: flex; justify-content: flex-end; gap: 0.5rem; padding: 0.85rem 1.1rem; border-top: 1px solid var(--ik-panel-border, #e5e7eb); }
	.iikiti-ch-btn { padding: 0.45rem 0.9rem; border-radius: 6px; font-size: 0.85rem; font-weight: 500; cursor: pointer; border: 1px solid transparent; }
	.iikiti-ch-btn--secondary { background: transparent; border-color: var(--ik-panel-border, #d1d5db); color: inherit; }
	.iikiti-ch-btn--primary { background: var(--ik-accent, #2563eb); color: #fff; }
	.iikiti-ch-btn:disabled { opacity: 0.6; cursor: not-allowed; }
	.iikiti-ch-btn:focus-visible, .iikiti-ch-close:focus-visible, .iikiti-ch-jump:focus-visible { outline: 2px solid var(--ik-accent, #2563eb); outline-offset: 2px; }
</style>
