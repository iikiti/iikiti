<script lang="ts">
	export interface Props {
		docApi: {
			getContext(): {
				contextType: string;
				contextId: number;
				contentLocale: string | null;
				version: number;
				apiBase: string;
				apiToken: string;
				authHeaders: Record<string, string>;
				lockHeaders: Record<string, string>;
				readOnly: boolean;
			};
			applyServerDraftTree(nextTree: Record<string, unknown[]>, nextVersion: number): void;
			reloadLatest?: () => void;
		};
		initialMode?: string;
		initialRegionId?: string;
		initialTargetBlockId?: string | null;
		onClose: () => void;
	}

	let {
		docApi,
		initialMode = 'append_region',
		initialRegionId = 'main',
		initialTargetBlockId = null,
		onClose,
	}: Props = $props();

	let mode = $state(initialMode);
	let prompt = $state('');
	let refinementNote = $state('');
	let activeTab = $state<'preview' | 'diff'>('preview');
	let busy = $state(false);
	let applying = $state(false);
	let errorMessage = $state('');
	let errorStatus = $state<number | null>(null);
	let proposal = $state<{
		proposalId: string;
		summary: string;
		previewHtml: string;
		diff: { blocks?: Array<Record<string, unknown>> };
		warnings: string[];
		complianceFindings?: Array<{ code: string; category: string; severity: string; message: string }>;
		baseVersion: number;
	} | null>(null);

	let abortController: AbortController | null = null;

	function requestHeaders(ctx: ReturnType<Props['docApi']['getContext']>): Record<string, string> {
		return {
			'Content-Type': 'application/json',
			...(ctx.authHeaders ?? {}),
		};
	}

	async function runGenerate(isRegenerate = false) {
		const trimmed = prompt.trim();
		if (!trimmed) {
			errorMessage = 'Please describe the layout or changes you want to generate.';
			return;
		}
		abortController?.abort();
		abortController = new AbortController();
		busy = true;
		errorMessage = '';
		errorStatus = null;

		const ctx = docApi.getContext();
		try {
			const res = await fetch(`${ctx.apiBase}/editor/ai-authoring/generate`, {
				method: 'POST',
				credentials: 'same-origin',
				signal: abortController.signal,
				headers: requestHeaders(ctx),
				body: JSON.stringify({
					contextType: ctx.contextType,
					contextId: ctx.contextId,
					regionId: initialRegionId,
					mode,
					prompt: trimmed,
					targetBlockId: mode === 'refactor_block' ? initialTargetBlockId : null,
					contentLocale: ctx.contentLocale,
					refinementNote: isRegenerate ? refinementNote.trim() || null : null,
				}),
			});
			const data = await res.json().catch(() => ({}));
			if (!res.ok) {
				throw new Error(data.error ?? `Generation failed (${res.status}).`);
			}
			proposal = data;
			activeTab = 'preview';
		} catch (err) {
			if (err instanceof DOMException && err.name === 'AbortError') return;
			errorMessage = err instanceof Error ? err.message : 'Generation failed.';
		} finally {
			busy = false;
		}
	}

	async function applyProposal() {
		if (!proposal || applying) return;
		applying = true;
		errorMessage = '';
		errorStatus = null;
		const ctx = docApi.getContext();
		try {
			const res = await fetch(`${ctx.apiBase}/editor/ai-authoring/apply`, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					...requestHeaders(ctx),
					...ctx.lockHeaders,
					'If-Match': String(proposal.baseVersion),
				},
				body: JSON.stringify({
					proposalId: proposal.proposalId,
					contextType: ctx.contextType,
					contextId: ctx.contextId,
					contentLocale: ctx.contentLocale,
				}),
			});
			const data = await res.json().catch(() => ({}));
			if (!res.ok) {
				errorStatus = res.status;
				throw new Error(data.error ?? `Apply failed (${res.status}).`);
			}
			docApi.applyServerDraftTree(data.tree, data.version);
			const notify = (window as unknown as { iikiti?: { notifications?: { notify?: (n: Record<string, unknown>) => void } } }).iikiti?.notifications?.notify;
			const checkpointMsg = data.checkpointNumber
				? `AI layout applied to draft (checkpoint #${data.checkpointNumber} saved).`
				: 'AI layout applied to localized draft.';
			notify?.({ message: checkpointMsg, type: 'success' });
			onClose();
		} catch (err) {
			errorMessage = err instanceof Error ? err.message : 'Could not apply draft.';
		} finally {
			applying = false;
		}
	}

	function closeModal() {
		abortController?.abort();
		onClose();
	}

	function handleKeydown(e: KeyboardEvent) {
		if (e.key === 'Escape') {
			closeModal();
		}
	}
</script>

<svelte:window onkeydown={handleKeydown} />

<div class="ik-ai-backdrop" role="presentation" onclick={(e) => { if (e.target === e.currentTarget) closeModal(); }}>
	<div class="ik-ai-dialog" role="dialog" aria-modal="true" aria-labelledby="ik-ai-dialog-title">
		<header class="ik-ai-dialog__header">
			<h2 id="ik-ai-dialog-title">AI Page &amp; Block Authoring</h2>
			<button type="button" onclick={closeModal} aria-label="Close">×</button>
		</header>

		{#if errorMessage}
			<div class="ik-ai-dialog__error" role="alert">
				<span>{errorMessage}</span>
				{#if errorStatus === 409}
					<button type="button" onclick={() => runGenerate(true)}>Regenerate on latest draft</button>
				{:else if errorStatus === 423}
					<button type="button" onclick={() => { docApi.reloadLatest?.(); onClose(); }}>Reload latest draft</button>
				{/if}
			</div>
		{/if}

		<div class="ik-ai-dialog__body">
			<div class="ik-ai-dialog__controls">
				<label>
					<span>Mode</span>
					<select bind:value={mode} disabled={busy || applying}>
						<option value="append_region">Append to region ({initialRegionId})</option>
						<option value="replace_region">Replace region ({initialRegionId})</option>
						{#if initialTargetBlockId}
							<option value="refactor_block">Refactor selected block</option>
						{/if}
					</select>
				</label>

				<label>
					<span>Prompt</span>
					<textarea rows="3" maxlength="4000" bind:value={prompt} disabled={busy || applying} placeholder="Describe the section or layout you want to generate…"></textarea>
				</label>

				{#if !proposal}
					<div class="ik-ai-dialog__actions">
						<button type="button" class="primary" disabled={busy} onclick={() => runGenerate(false)}>
							{busy ? 'Generating…' : 'Generate Preview'}
						</button>
						{#if busy}
							<button type="button" onclick={() => abortController?.abort()}>Cancel</button>
						{/if}
					</div>
				{/if}
			</div>

			{#if proposal}
				<div class="ik-ai-dialog__summary">
					<strong>Summary:</strong> {proposal.summary}
				</div>

				{#if proposal.warnings?.length}
					<ul class="ik-ai-dialog__warnings">
						{#each proposal.warnings as warning}
							<li>{warning}</li>
						{/each}
					</ul>
				{/if}

				{#if proposal.complianceFindings?.length}
					<div class="ik-ai-dialog__warnings" role="status" aria-live="polite">
						<strong>Brand &amp; Compliance notices ({proposal.complianceFindings.length}):</strong>
						<ul>
							{#each proposal.complianceFindings.slice(0, 6) as finding, fIdx (`${finding.code}:${fIdx}`)}
								<li class="ik-ai-finding--{finding.severity}">[{finding.severity.toUpperCase()} / {finding.category}] {finding.message}</li>
							{/each}
							{#if proposal.complianceFindings.length > 6}
								<li>+{proposal.complianceFindings.length - 6} more notice(s) — open Brand &amp; Compliance panel after applying.</li>
							{/if}
						</ul>
					</div>
				{/if}

				<div class="ik-ai-dialog__tabs" role="tablist">
					<button type="button" role="tab" aria-selected={activeTab === 'preview'} onclick={() => (activeTab = 'preview')}>Visual Preview</button>
					<button type="button" role="tab" aria-selected={activeTab === 'diff'} onclick={() => (activeTab = 'diff')}>
						Structured Diff ({proposal.diff?.blocks?.length ?? 0})
					</button>
				</div>

				{#if activeTab === 'preview'}
					<iframe class="ik-ai-dialog__iframe" title="AI Layout Preview" sandbox="" srcdoc={proposal.previewHtml}></iframe>
				{:else}
					<ul class="ik-ai-dialog__diff">
						{#each proposal.diff?.blocks ?? [] as change}
							<li>
								<span class="badge" data-kind={String(change.kind ?? '')}>{String(change.kind ?? '')}</span>
								<code>{String(change.blockType ?? '')}</code>
								<span>({String(change.region ?? '')})</span>
							</li>
						{/each}
					</ul>
				{/if}

				<label>
					<span>Refinement note (optional)</span>
					<input type="text" bind:value={refinementNote} disabled={busy || applying} placeholder="e.g. Make the cards 3 columns and shorten the copy" />
				</label>

				<div class="ik-ai-dialog__actions">
					<button type="button" class="primary" disabled={applying || busy} onclick={applyProposal}>
						{applying
							? 'Applying…'
							: docApi.getContext().contentLocale
								? 'Apply to Draft (localized draft)'
								: 'Apply to Draft (creates checkpoint)'}
					</button>
					<button type="button" disabled={busy || applying} onclick={() => runGenerate(true)}>
						{busy ? 'Regenerating…' : 'Regenerate'}
					</button>
					<button type="button" disabled={applying} onclick={() => { proposal = null; }}>Discard</button>
				</div>
			{/if}
		</div>
	</div>
</div>

<style>
	.ik-ai-backdrop { position: fixed; inset: 0; z-index: var(--iikiti-z-modal, 3500); background: rgba(0, 0, 0, 0.55); display: flex; align-items: center; justify-content: center; padding: 1rem; }
	.ik-ai-dialog { width: min(56rem, 100%); max-height: 90vh; overflow: auto; background: var(--ik-panel-bg, #fff); color: var(--ik-panel-text, #111); border-radius: 0.75rem; border: 1px solid var(--ik-panel-border, #cbd5e1); padding: 1.25rem; display: flex; flex-direction: column; gap: 1rem; }
	.ik-ai-dialog__header { display: flex; align-items: center; justify-content: space-between; }
	.ik-ai-dialog__body { display: flex; flex-direction: column; gap: 0.75rem; }
	.ik-ai-dialog__controls { display: flex; flex-direction: column; gap: 0.75rem; }
	.ik-ai-dialog__controls label { display: flex; flex-direction: column; gap: 0.3rem; font-size: 0.9rem; }
	.ik-ai-dialog__iframe { width: 100%; height: 22rem; border: 1px solid var(--ik-panel-border, #cbd5e1); border-radius: 0.5rem; background: #fff; }
	.ik-ai-dialog__tabs, .ik-ai-dialog__actions { display: flex; gap: 0.5rem; flex-wrap: wrap; }
	.ik-ai-dialog__tabs button[aria-selected='true'], button.primary { background: var(--ik-accent, #2563eb); color: #fff; border-color: var(--ik-accent, #2563eb); }
	.ik-ai-dialog__error { padding: 0.6rem 0.8rem; border-radius: 0.4rem; background: color-mix(in srgb, var(--iikiti-danger, #dc2626) 14%, transparent); color: var(--iikiti-danger, #dc2626); border: 1px solid var(--iikiti-danger, #dc2626); }
	.ik-ai-dialog__warnings { padding: 0.6rem 0.8rem; border-radius: 0.4rem; background: color-mix(in srgb, var(--iikiti-warning, #d97706) 12%, transparent); border: 1px solid var(--iikiti-warning, #d97706); font-size: 0.85rem; }
	.ik-ai-dialog__warnings ul { margin: 0.35rem 0 0; padding-left: 1.2rem; }
	.ik-ai-finding--error { color: var(--iikiti-danger, #dc2626); font-weight: 500; }
	.ik-ai-dialog__diff { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 0.35rem; max-height: 18rem; overflow: auto; }
</style>
