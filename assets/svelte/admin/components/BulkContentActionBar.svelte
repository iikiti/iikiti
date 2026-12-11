<script lang="ts">
	import type { ApiClient } from '$lib/api';

	export interface BulkTargetItem {
		objectType: 'page' | 'customcontententry';
		objectId: number;
		title?: string;
	}

	type BulkActionKey =
		| 'publish'
		| 'unpublish'
		| 'archive'
		| 'transition'
		| 'assign_terms'
		| 'set_author'
		| 'set_locale'
		| 'create_translation_jobs';

	interface Props {
		api: ApiClient;
		selectedItems: BulkTargetItem[];
		supportedLocales?: string[];
		onClear: () => void;
		onCompleted: () => void;
	}

	let {
		api,
		selectedItems = [],
		supportedLocales = [],
		onClear,
		onCompleted,
	}: Props = $props();

	let activeAction = $state<BulkActionKey | null>(null);
	let atomic = $state(true);
	let busy = $state(false);
	let error = $state('');
	let resultMessage = $state('');
	let failedList = $state<Array<{ objectType: string; objectId: number; error: string }>>([]);

	// Dry-run report
	let dryRunReport = $state<{
		valid: number;
		failed: Array<{ objectType: string; objectId: number; error: string }>;
		total: number;
	} | null>(null);

	// Parameterized inputs
	let transitionName = $state('');
	let termMode = $state<'add' | 'remove' | 'replace'>('add');
	let selectedTermIds = $state<number[]>([]);
	let availableTerms = $state<Array<{ id: number; name: string; taxonomyName: string }>>([]);
	let loadingTerms = $state(false);
	let selectedAuthorId = $state('');
	let availableUsers = $state<Array<{ id: number; username: string }>>([]);
	let selectedLocale = $state('');
	let targetLocalesInput = $state('');
	let sourceLocaleInput = $state('');

	async function openAction(action: BulkActionKey): Promise<void> {
		activeAction = action;
		error = '';
		resultMessage = '';
		failedList = [];
		dryRunReport = null;

		if (action === 'assign_terms' && availableTerms.length === 0) {
			await loadTerms();
		} else if (action === 'set_author' && availableUsers.length === 0) {
			await loadUsers();
		}
	}

	async function loadTerms(): Promise<void> {
		loadingTerms = true;
		try {
			const taxRes = await api.get<{ items?: Array<{ id: number; label?: string; slug?: string }> }>('/admin/taxonomies');
			const taxes = Array.isArray(taxRes?.items) ? taxRes.items : [];
			const perTax = await Promise.all(
				taxes.map(async (tax) => {
					const termRes = await api.get<{ items?: Array<{ id: number; name: string }> }>(`/admin/taxonomies/${tax.id}/terms`);
					const taxLabel = String(tax.label ?? tax.slug ?? `Taxonomy #${tax.id}`);
					return (termRes?.items ?? []).map((term) => ({
						id: Number(term.id),
						name: String(term.name),
						taxonomyName: taxLabel,
					}));
				}),
			);
			availableTerms = perTax.flat();
		} catch {
			availableTerms = [];
		} finally {
			loadingTerms = false;
		}
	}

	async function loadUsers(): Promise<void> {
		try {
			const res = await (api as any).getUsers();
			const members = Array.isArray(res?.members) ? res.members : [];
			availableUsers = members.map((u: any) => ({
				id: Number(u.id),
				username: String(u.username ?? u.email ?? `User #${u.id}`),
			}));
		} catch {
			availableUsers = [];
		}
	}

	function buildParams(): Record<string, unknown> {
		switch (activeAction) {
			case 'transition':
				return { transition: transitionName.trim() };
			case 'assign_terms':
				return { mode: termMode, termIds: selectedTermIds };
			case 'set_author':
				return { authorId: Number(selectedAuthorId) };
			case 'set_locale':
				return { locale: selectedLocale.trim() };
			case 'create_translation_jobs': {
				const targets = targetLocalesInput
					.split(',')
					.map((s) => s.trim())
					.filter(Boolean);
				return {
					targetLocales: targets,
					...(sourceLocaleInput.trim() ? { sourceLocale: sourceLocaleInput.trim() } : {}),
				};
			}
			default:
				return {};
		}
	}

	async function runDryRun(): Promise<void> {
		if (!activeAction || selectedItems.length === 0 || busy) return;
		busy = true;
		error = '';
		dryRunReport = null;
		try {
			const res = await api.request('/admin/content/bulk', {
				method: 'POST',
				body: JSON.stringify({
					action: activeAction,
					items: selectedItems.map((i) => ({ objectType: i.objectType, objectId: i.objectId })),
					params: buildParams(),
					atomic,
					dryRun: true,
				}),
			});
			dryRunReport = {
				valid: Number(res?.summary?.valid ?? 0),
				failed: Array.isArray(res?.failed) ? res.failed : [],
				total: Number(res?.summary?.total ?? selectedItems.length),
			};
		} catch (e) {
			error = e instanceof Error ? e.message : 'Dry-run validation failed.';
		} finally {
			busy = false;
		}
	}

	async function confirmExecute(): Promise<void> {
		if (!activeAction || selectedItems.length === 0 || busy) return;
		busy = true;
		error = '';
		resultMessage = '';
		failedList = [];
		try {
			const res = await api.request('/admin/content/bulk', {
				method: 'POST',
				body: JSON.stringify({
					action: activeAction,
					items: selectedItems.map((i) => ({ objectType: i.objectType, objectId: i.objectId })),
					params: buildParams(),
					atomic,
					dryRun: false,
				}),
			});
			const summary = res?.summary ?? { succeeded: 0, failed: 0, total: selectedItems.length };
			resultMessage = `Bulk ${activeAction}: ${summary.succeeded}/${summary.total} succeeded, ${summary.failed} failed.`;
			failedList = Array.isArray(res?.failed) ? res.failed : [];
			activeAction = null;
			dryRunReport = null;
			onCompleted();
		} catch (e) {
			const body = (e as any)?.body;
			if (Array.isArray(body?.failed) && body.failed.length > 0) {
				failedList = body.failed;
				error = body.error || `Bulk ${activeAction} failed for ${body.failed.length} item(s).`;
			} else {
				error = e instanceof Error ? e.message : 'Bulk operation failed.';
			}
		} finally {
			busy = false;
		}
	}

	function invalidateDryRun(): void {
		dryRunReport = null;
		failedList = [];
	}

	function handleModalKeydown(e: KeyboardEvent): void {
		if (e.key === 'Escape' && !busy) {
			activeAction = null;
			dryRunReport = null;
		}
	}

	function toggleTerm(id: number): void {
		invalidateDryRun();
		if (selectedTermIds.includes(id)) {
			selectedTermIds = selectedTermIds.filter((t) => t !== id);
		} else {
			selectedTermIds = [...selectedTermIds, id];
		}
	}
</script>

{#if resultMessage}
	<div class="bulk-notice" role="status">
		<span>{resultMessage}</span>
		{#if failedList.length > 0}
			<ul>
				{#each failedList as f}
					<li>{f.objectType}#{f.objectId}: {f.error}</li>
				{/each}
			</ul>
		{/if}
		<button type="button" onclick={() => { resultMessage = ''; failedList = []; }}>Dismiss</button>
	</div>
{/if}

{#if selectedItems.length > 0}
	<div class="bulk-floating-bar" role="region" aria-label="Bulk content actions">
		<strong>{selectedItems.length} selected</strong>
		<div class="bulk-actions">
			<button type="button" onclick={() => void openAction('publish')} disabled={busy}>Publish</button>
			<button type="button" onclick={() => void openAction('unpublish')} disabled={busy}>Unpublish</button>
			<button type="button" onclick={() => void openAction('archive')} disabled={busy}>Archive</button>
			<button type="button" onclick={() => void openAction('transition')} disabled={busy}>Transition…</button>
			<button type="button" onclick={() => void openAction('assign_terms')} disabled={busy}>Terms…</button>
			<button type="button" onclick={() => void openAction('set_author')} disabled={busy}>Author…</button>
			<button type="button" onclick={() => void openAction('set_locale')} disabled={busy}>Locale…</button>
			<button type="button" onclick={() => void openAction('create_translation_jobs')} disabled={busy}>Translate…</button>
		</div>
		<button type="button" class="clear-btn" onclick={onClear} disabled={busy}>Clear</button>
	</div>
{/if}

{#if activeAction}
	<div class="bulk-modal-backdrop" onkeydown={handleModalKeydown} tabindex="-1">
		<div class="bulk-modal" role="dialog" aria-modal="true" aria-labelledby="bulk-modal-title">
			<h3 id="bulk-modal-title">Bulk {activeAction.replace(/_/g, ' ')} ({selectedItems.length} items)</h3>

			{#if error}
				<div class="bulk-error" role="alert">
					<div>{error}</div>
					{#if failedList.length > 0}
						<ul>
							{#each failedList as f}
								<li>{f.objectType}#{f.objectId}: {f.error}</li>
							{/each}
						</ul>
					{/if}
				</div>
			{/if}

			{#if activeAction === 'transition'}
				<label>
					<span>Transition name</span>
					<input type="text" bind:value={transitionName} oninput={invalidateDryRun} placeholder="e.g. submit_for_review, approve" />
				</label>
			{:else if activeAction === 'assign_terms'}
				<label>
					<span>Mode</span>
					<select bind:value={termMode} onchange={invalidateDryRun}>
						<option value="add">Add terms</option>
						<option value="remove">Remove terms</option>
						<option value="replace">Replace all terms</option>
					</select>
				</label>
				<div class="term-picker">
					{#if loadingTerms}
						<p class="muted">Loading taxonomy terms…</p>
					{:else}
						{#each availableTerms as term (term.id)}
							<label class="term-opt">
								<input type="checkbox" checked={selectedTermIds.includes(term.id)} onchange={() => toggleTerm(term.id)} />
								{term.taxonomyName}: {term.name}
							</label>
						{/each}
						{#if availableTerms.length === 0}
							<p class="muted">No taxonomy terms available.</p>
						{/if}
					{/if}
				</div>
			{:else if activeAction === 'set_author'}
				<label>
					<span>Author</span>
					<select bind:value={selectedAuthorId} onchange={invalidateDryRun}>
						<option value="">Select user…</option>
						{#each availableUsers as user (user.id)}
							<option value={String(user.id)}>{user.username} (#{user.id})</option>
						{/each}
					</select>
				</label>
			{:else if activeAction === 'set_locale'}
				<label>
					<span>Content locale (BCP 47)</span>
					<input type="text" bind:value={selectedLocale} oninput={invalidateDryRun} list="bulk-locales-list" placeholder="e.g. en-US, fr-CA" />
					<datalist id="bulk-locales-list">
						{#each supportedLocales as loc}
							<option value={loc}></option>
						{/each}
					</datalist>
				</label>
			{:else if activeAction === 'create_translation_jobs'}
				<label>
					<span>Target locales (comma-separated BCP 47)</span>
					<input type="text" bind:value={targetLocalesInput} oninput={invalidateDryRun} placeholder="fr-CA, de-DE, es-ES" />
				</label>
				<label>
					<span>Source locale (optional)</span>
					<input type="text" bind:value={sourceLocaleInput} oninput={invalidateDryRun} placeholder="Defaults to item locale" />
				</label>
			{/if}

			<label class="atomic-toggle">
				<input type="checkbox" bind:checked={atomic} onchange={invalidateDryRun} />
				Atomic (all-or-nothing transaction; uncheck for partial mode)
			</label>

			{#if dryRunReport}
				<div class="dry-run-box">
					<strong>Pre-flight check:</strong>
					<span>{dryRunReport.valid} of {dryRunReport.total} items ready, {dryRunReport.failed.length} will fail.</span>
					{#if dryRunReport.failed.length > 0}
						<ul>
							{#each dryRunReport.failed as f}
								<li>{f.objectType}#{f.objectId}: {f.error}</li>
							{/each}
						</ul>
					{/if}
				</div>
			{/if}

			<div class="modal-footer">
				<button type="button" onclick={() => { activeAction = null; dryRunReport = null; }} disabled={busy}>Cancel</button>
				<button type="button" onclick={() => void runDryRun()} disabled={busy}>
					{busy ? 'Checking…' : 'Preview (Dry Run)'}
				</button>
				<button
					type="button"
					class="primary"
					onclick={() => void confirmExecute()}
					disabled={busy || (atomic && dryRunReport !== null && dryRunReport.failed.length > 0)}
				>
					{busy ? 'Applying…' : 'Confirm & Apply'}
				</button>
			</div>
		</div>
	</div>
{/if}

<style>
	.bulk-floating-bar {
		position: sticky;
		bottom: 1rem;
		z-index: 30;
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 0.75rem;
		padding: 0.75rem 1rem;
		margin-top: 1rem;
		background: #0f172a;
		color: #f8fafc;
		border-radius: 0.5rem;
		box-shadow: 0 10px 25px rgba(15, 23, 42, 0.25);
	}
	.bulk-actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.35rem;
		flex: 1;
	}
	.bulk-floating-bar button {
		padding: 0.3rem 0.65rem;
		border: 1px solid #475569;
		border-radius: 0.375rem;
		background: #1e293b;
		color: #f8fafc;
		font-size: 0.8rem;
		cursor: pointer;
	}
	.bulk-floating-bar button:hover {
		background: #334155;
	}
	.clear-btn {
		background: transparent !important;
	}
	.bulk-modal-backdrop {
		position: fixed;
		inset: 0;
		z-index: 50;
		background: rgba(15, 23, 42, 0.5);
		display: flex;
		align-items: center;
		justify-content: center;
		padding: 1rem;
	}
	.bulk-modal {
		background: #fff;
		border-radius: 0.5rem;
		padding: 1.25rem;
		width: min(34rem, 100%);
		max-height: 85vh;
		overflow-y: auto;
		display: flex;
		flex-direction: column;
		gap: 0.75rem;
	}
	.bulk-modal label {
		display: flex;
		flex-direction: column;
		gap: 0.25rem;
		font-size: 0.875rem;
	}
	.bulk-modal input[type='text'],
	.bulk-modal select {
		padding: 0.4rem 0.6rem;
		border: 1px solid #cbd5e1;
		border-radius: 0.375rem;
	}
	.atomic-toggle {
		flex-direction: row !important;
		align-items: center;
		gap: 0.5rem !important;
	}
	.term-picker {
		max-height: 10rem;
		overflow-y: auto;
		border: 1px solid #e2e8f0;
		border-radius: 0.375rem;
		padding: 0.5rem;
		display: flex;
		flex-direction: column;
		gap: 0.25rem;
	}
	.term-opt {
		flex-direction: row !important;
		align-items: center;
		gap: 0.4rem !important;
	}
	.dry-run-box {
		background: #f8fafc;
		border: 1px solid #cbd5e1;
		border-radius: 0.375rem;
		padding: 0.65rem;
		font-size: 0.82rem;
	}
	.bulk-error {
		background: #fee2e2;
		color: #991b1b;
		padding: 0.5rem 0.75rem;
		border-radius: 0.375rem;
		font-size: 0.85rem;
	}
	.bulk-notice {
		background: #ecfdf5;
		border: 1px solid #6ee7b7;
		color: #065f46;
		padding: 0.6rem 0.85rem;
		border-radius: 0.375rem;
		margin-bottom: 0.75rem;
		font-size: 0.85rem;
	}
	.modal-footer {
		display: flex;
		justify-content: flex-end;
		gap: 0.5rem;
		margin-top: 0.5rem;
	}
	.modal-footer button {
		padding: 0.4rem 0.8rem;
		border: 1px solid #cbd5e1;
		border-radius: 0.375rem;
		background: #fff;
		cursor: pointer;
	}
	.modal-footer button.primary {
		background: #1d4ed8;
		border-color: #1d4ed8;
		color: #fff;
	}
</style>
