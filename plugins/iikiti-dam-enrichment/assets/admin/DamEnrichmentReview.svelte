<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	let loading = $state(true);
	let saving = $state(false);
	let acting = $state(false);
	let rerunning = $state(false);
	let error = $state('');
	let message = $state('');

	let proposal = $state<Record<string, unknown> | null>(null);
	let proposedAlt = $state<Record<string, string>>({});
	let proposedDescription = $state<Record<string, string>>({});
	let tagsInput = $state('');
	let proposedOcrText = $state('');
	let decorativeSuggested = $state(false);
	let reviewNotes = $state('');

	function resolveLookupId(): string {
		const hash = window.location.hash ?? '';
		const queryIndex = hash.indexOf('?');
		if (queryIndex !== -1) {
			const query = new URLSearchParams(hash.slice(queryIndex + 1));
			const id = query.get('id');
			if (id && /^\d+$/.test(id.trim())) {
				return id.trim();
			}
		}

		const search = new URLSearchParams(window.location.search ?? '');
		const searchId = search.get('id');
		if (searchId && /^\d+$/.test(searchId.trim())) {
			return searchId.trim();
		}

		return '';
	}

	async function load(): Promise<void> {
		loading = true;
		error = '';
		const id = resolveLookupId();
		if (!id) {
			error = 'Missing workflow instance or proposal ID.';
			loading = false;
			return;
		}
		try {
			let data: Record<string, unknown>;
			try {
				data = await api.request(`/admin/plugins/iikiti-dam-enrichment/proposals/by-instance/${encodeURIComponent(id)}`);
			} catch (cause) {
				const errMsg = cause instanceof Error ? cause.message : '';
				if (!errMsg.includes('404') && !errMsg.toLowerCase().includes('not found')) {
					throw cause;
				}
				data = await api.request(`/admin/plugins/iikiti-dam-enrichment/proposals/${encodeURIComponent(id)}`);
			}
			proposal = data;
			proposedAlt = { ...((data.proposedAlt as Record<string, string>) ?? {}) };
			proposedDescription = { ...((data.proposedDescription as Record<string, string>) ?? {}) };
			tagsInput = Array.isArray(data.proposedTags) ? (data.proposedTags as string[]).join(', ') : '';
			proposedOcrText = String(data.proposedOcrText ?? '');
			decorativeSuggested = Boolean(data.decorativeSuggested);
			reviewNotes = String(data.reviewNotes ?? '');
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to load enrichment proposal.';
		} finally {
			loading = false;
		}
	}

	async function saveEdits(reloadAfter = true): Promise<boolean> {
		if (!proposal?.id) return false;
		saving = true;
		error = '';
		message = '';
		try {
			const proposedTags = tagsInput
				.split(',')
				.map((t) => t.trim())
				.filter((t) => t.length > 0);
			await api.request(`/admin/plugins/iikiti-dam-enrichment/proposals/${proposal.id}`, {
				method: 'PUT',
				body: JSON.stringify({
					proposedAlt,
					proposedDescription,
					proposedTags,
					proposedOcrText,
					decorativeSuggested,
					reviewNotes,
				}),
			});
			message = 'Proposal edits saved.';
			if (reloadAfter) {
				await load();
			}
			return true;
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to save proposal edits.';
			return false;
		} finally {
			saving = false;
		}
	}

	async function transition(name: 'approve' | 'approve_and_publish' | 'reject'): Promise<void> {
		if (!proposal?.workflowInstanceId) return;
		acting = true;
		error = '';
		message = '';
		try {
			if (name !== 'reject') {
				const saved = await saveEdits(false);
				if (!saved) {
					return;
				}
			}
			await api.request(`/admin/workflows/instances/${proposal.workflowInstanceId}/transitions/${name}`, {
				method: 'POST',
				body: JSON.stringify({ data: { reviewNotes } }),
			});
			message = `Applied transition: ${name.replaceAll('_', ' ')}.`;
			await load();
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to complete workflow transition.';
		} finally {
			acting = false;
		}
	}

	async function rerunEnrichment(): Promise<void> {
		if (!proposal?.assetId) return;
		rerunning = true;
		error = '';
		message = '';
		try {
			await api.request(`/admin/plugins/iikiti-dam-enrichment/assets/${proposal.assetId}/enrich`, {
				method: 'POST',
				body: '{}',
			});
			message = 'Re-enrichment queued. Refresh shortly or check the Workflow Task Inbox.';
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to queue re-enrichment.';
		} finally {
			rerunning = false;
		}
	}

	onMount(() => {
		void load();
	});
</script>

<section class="space-y-5 p-6">
	<header class="flex flex-wrap items-center justify-between gap-4">
		<div>
			<p class="text-xs uppercase tracking-[0.24em] text-text-muted">Workflow Task Inbox</p>
			<h1 class="mt-1 text-2xl font-semibold text-text">Review AI DAM Enrichment</h1>
		</div>
		<a class="iikiti-btn iikiti-btn--secondary" href="#/workflows/tasks">Back to Task Inbox</a>
	</header>

	{#if error}<div role="alert" aria-live="assertive" class="rounded border border-danger/30 bg-danger/5 px-4 py-3 text-sm text-danger">{error}</div>{/if}
	{#if message}<div role="status" aria-live="polite" class="rounded border border-success/30 bg-success/5 px-4 py-3 text-sm text-success">{message}</div>{/if}

	{#if loading}
		<p class="text-sm text-text-muted">Loading proposal…</p>
	{:else if proposal}
		{@const asset = (proposal.asset ?? {}) as Record<string, unknown>}
		{@const locales = (proposal.targetLocales ?? []) as string[]}
		{@const isPending = proposal.status === 'pending'}
		{@const previewUrl = typeof proposal.previewUrl === 'string' && proposal.previewUrl.length > 0 ? proposal.previewUrl : null}
		<div class="grid gap-6 lg:grid-cols-[minmax(18rem,0.75fr)_minmax(26rem,1.25fr)]">
			<div class="space-y-4 rounded-lg border border-border bg-surface p-4">
				<h2 class="text-sm font-semibold text-text">{String(asset.title ?? `Asset #${proposal.assetId}`)}</h2>
				<p class="text-xs text-text-muted">
					{String(asset.mimeType ?? '')} · status: <strong>{String(proposal.status)}</strong> · visibility: {String(asset.visibility ?? 'private')}
				</p>
				{#if previewUrl}
					<img class="max-h-72 w-full rounded border border-border object-contain" src={previewUrl} alt={proposedAlt[locales[0] ?? 'en'] ?? ''} />
				{/if}
				<p class="text-xs text-text-muted">
					Provider: {String(proposal.provider ?? 'n/a')} ({String(proposal.model ?? 'n/a')}) · OCR: {String(proposal.ocrEngine ?? 'none')}
				</p>
				{#if proposal.stale}
					<div role="alert" class="space-y-2 rounded bg-warning/10 p-3 text-xs text-warning">
						<p>Asset file changed since this proposal was generated. Re-run enrichment before approving.</p>
						<button type="button" class="iikiti-btn iikiti-btn--secondary" disabled={rerunning} onclick={() => void rerunEnrichment()}>
							{rerunning ? 'Queuing…' : 'Re-run Enrichment'}
						</button>
					</div>
				{/if}
			</div>

			<div class="space-y-4 rounded-lg border border-border bg-surface p-5">
				<label class="flex items-center gap-2 text-sm">
					<input type="checkbox" disabled={!isPending} bind:checked={decorativeSuggested} />
					<span>Mark as decorative image (empty WCAG alt text)</span>
				</label>

				{#each locales as locale (locale)}
					<div class="space-y-2 rounded border border-border p-3">
						<div class="text-xs font-semibold uppercase tracking-wide text-text-muted">{locale}</div>
						<label class="block text-xs text-text-muted">
							WCAG Alt Text ({(proposedAlt[locale] ?? '').length}/150)
							<input class="admin-input mt-1 w-full" type="text" maxlength="150" disabled={!isPending || decorativeSuggested} value={proposedAlt[locale] ?? ''} oninput={(e) => (proposedAlt = { ...proposedAlt, [locale]: e.currentTarget.value })} />
						</label>
						<label class="block text-xs text-text-muted">
							Description ({(proposedDescription[locale] ?? '').length}/1000)
							<textarea class="admin-input mt-1 w-full" rows="2" maxlength="1000" disabled={!isPending} value={proposedDescription[locale] ?? ''} oninput={(e) => (proposedDescription = { ...proposedDescription, [locale]: e.currentTarget.value })}></textarea>
						</label>
					</div>
				{/each}

				<label class="block text-xs text-text-muted">
					Tags (comma-separated)
					<input class="admin-input mt-1 w-full" type="text" disabled={!isPending} bind:value={tagsInput} />
				</label>

				<label class="block text-xs text-text-muted">
					OCR Extracted Text
					<textarea class="admin-input mt-1 w-full font-mono text-xs" rows="6" disabled={!isPending} bind:value={proposedOcrText}></textarea>
				</label>

				<label class="block text-xs text-text-muted">
					Review Notes (optional)
					<textarea class="admin-input mt-1 w-full" rows="2" maxlength="2000" disabled={!isPending} bind:value={reviewNotes}></textarea>
				</label>

				{#if isPending}
					<div class="flex flex-wrap gap-2 pt-2">
						<button type="button" class="iikiti-btn iikiti-btn--secondary" disabled={saving || acting} onclick={() => void saveEdits()}>Save Edits</button>
						<button type="button" class="iikiti-btn iikiti-btn--primary" disabled={saving || acting || Boolean(proposal.stale)} onclick={() => void transition('approve')}>Approve</button>
						<button type="button" class="iikiti-btn iikiti-btn--primary" disabled={saving || acting || Boolean(proposal.stale)} onclick={() => void transition('approve_and_publish')}>Approve &amp; Publish</button>
						<button type="button" class="iikiti-btn iikiti-btn--secondary" disabled={saving || acting} onclick={() => void transition('reject')}>Reject</button>
					</div>
				{/if}
			</div>
		</div>
	{/if}
</section>
