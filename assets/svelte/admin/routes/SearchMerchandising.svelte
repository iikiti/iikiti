<script lang="ts">
	import { onMount } from 'svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';

	interface Props {
		api: any;
		debug?: boolean;
	}

	interface TargetRow {
		id?: number;
		action: 'pin' | 'boost' | 'demote' | 'hide';
		objectType: string;
		objectId: number;
		position: number | null;
		weight: number | null;
	}

	interface BannerConfig {
		title: string;
		body?: string;
		ctaLabel?: string;
		ctaUrl?: string;
		imageAssetId?: number | null;
		placement: 'top' | 'sidebar' | 'inline';
		variant: 'info' | 'promo' | 'accent' | 'warning';
	}

	interface MerchRule {
		id?: number;
		siteId: number;
		indexSlug: string | null;
		name: string;
		description?: string | null;
		enabled: boolean;
		priority: number;
		matchType: 'exact' | 'contains' | 'starts_with' | 'regex' | 'all_queries';
		queryPattern: string;
		startsAt: string | null;
		endsAt: string | null;
		bannerConfig: BannerConfig | null;
		targets: TargetRow[];
	}

	interface SynonymEntry {
		id?: number;
		siteId: number;
		indexSlug: string | null;
		type: 'equivalent' | 'one_way' | 'typo_override';
		sourceTerm: string | null;
		terms: string[];
		enabled: boolean;
		notes?: string | null;
	}

	let { api }: Props = $props();

	let activeTab = $state<'rules' | 'synonyms' | 'preview'>('rules');
	let loading = $state(true);
	let error = $state<string | null>(null);
	let notice = $state<string | null>(null);
	let siteId = $state<number>(1);
	let isGlobalAdmin = $state(false);

	let rules = $state<MerchRule[]>([]);
	let synonyms = $state<SynonymEntry[]>([]);

	// Inline delete confirmations & busy states
	let confirmDeleteRuleId = $state<number | null>(null);
	let deletingRuleId = $state<number | null>(null);
	let confirmDeleteSynonymId = $state<number | null>(null);
	let deletingSynonymId = $state<number | null>(null);

	// Rule form state
	let editingRule = $state<MerchRule | null>(null);
	let hasBanner = $state(false);
	let savingRule = $state(false);

	// Synonym form state
	let editingSynonym = $state<SynonymEntry | null>(null);
	let synonymTermsText = $state('');
	let synonymGlobal = $state(false);
	let savingSynonym = $state(false);

	// Preview simulator state
	let previewQuery = $state('');
	let previewSlug = $state('frontend');
	let previewMode = $state<'hybrid' | 'lexical' | 'semantic'>('hybrid');
	let previewAt = $state('');
	let previewLoading = $state(false);
	let previewResult = $state<any>(null);

	function safeHref(raw: unknown): string | null {
		if (typeof raw !== 'string') return null;
		const trimmed = raw.trim();
		if (/^(\/(?!\/)|https?:\/\/)/i.test(trimmed)) return trimmed;
		return null;
	}

	function isExternalHref(url: string): boolean {
		return /^https?:\/\//i.test(url);
	}

	async function loadAll() {
		loading = true;
		error = null;
		try {
			const [rulesRes, synRes] = await Promise.all([
				api.request('/admin/search/merchandising/rules'),
				api.request('/admin/search/merchandising/synonyms'),
			]);
			siteId = rulesRes?.siteId ?? synRes?.siteId ?? 1;
			isGlobalAdmin = Boolean(synRes?.isGlobalAdmin);
			rules = Array.isArray(rulesRes?.items) ? rulesRes.items : [];
			synonyms = Array.isArray(synRes?.items) ? synRes.items : [];
		} catch (e: any) {
			error = e?.message ?? 'Failed to load search merchandising configuration';
		} finally {
			loading = false;
		}
	}

	function ruleStatus(rule: MerchRule): { label: string; cls: string } {
		if (!rule.enabled) {
			return { label: 'Disabled', cls: 'bg-slate-200 text-slate-800 dark:bg-slate-700 dark:text-slate-200' };
		}
		const now = Date.now();
		if (rule.startsAt && new Date(rule.startsAt).getTime() > now) {
			return { label: 'Scheduled', cls: 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-200' };
		}
		if (rule.endsAt && new Date(rule.endsAt).getTime() <= now) {
			return { label: 'Expired', cls: 'bg-rose-100 text-rose-800 dark:bg-rose-900/50 dark:text-rose-200' };
		}
		return { label: 'Active', cls: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200' };
	}

	function openNewRule() {
		editingRule = {
			siteId,
			indexSlug: 'frontend',
			name: '',
			description: '',
			enabled: true,
			priority: 100,
			matchType: 'contains',
			queryPattern: '',
			startsAt: null,
			endsAt: null,
			bannerConfig: null,
			targets: [],
		};
		hasBanner = false;
	}

	function openEditRule(rule: MerchRule) {
		editingRule = {
			...rule,
			targets: rule.targets.map((t) => ({ ...t })),
			bannerConfig: rule.bannerConfig ? { ...rule.bannerConfig } : null,
		};
		hasBanner = Boolean(rule.bannerConfig);
	}

	function addTarget() {
		if (!editingRule) return;
		editingRule.targets = [
			...editingRule.targets,
			{ action: 'pin', objectType: 'page', objectId: 1, position: 1, weight: null },
		];
	}

	function onTargetActionChange(target: TargetRow) {
		if (target.action === 'pin') {
			target.position = target.position && target.position >= 1 && target.position <= 50 ? target.position : 1;
			target.weight = null;
		} else if (target.action === 'boost') {
			target.position = null;
			target.weight = target.weight && target.weight >= 1.1 && target.weight <= 10.0 ? target.weight : 1.5;
		} else if (target.action === 'demote') {
			target.position = null;
			target.weight = target.weight && target.weight >= 0.05 && target.weight <= 0.95 ? target.weight : 0.5;
		} else {
			target.position = null;
			target.weight = null;
		}
	}

	function removeTarget(index: number) {
		if (!editingRule) return;
		editingRule.targets = editingRule.targets.filter((_, i) => i !== index);
	}

	async function saveRule() {
		if (!editingRule) return;
		savingRule = true;
		error = null;
		notice = null;
		try {
			const payload = {
				...editingRule,
				indexSlug: editingRule.indexSlug?.trim() || null,
				startsAt: editingRule.startsAt?.trim() || null,
				endsAt: editingRule.endsAt?.trim() || null,
				bannerConfig: hasBanner && editingRule.bannerConfig?.title?.trim()
					? {
							...editingRule.bannerConfig,
							imageAssetId: editingRule.bannerConfig.imageAssetId ? Number(editingRule.bannerConfig.imageAssetId) : null,
						}
					: null,
			};
			if (editingRule.id) {
				await api.request(`/admin/search/merchandising/rules/${editingRule.id}`, {
					method: 'PUT',
					body: JSON.stringify(payload),
				});
				notice = 'Merchandising rule updated.';
			} else {
				await api.request('/admin/search/merchandising/rules', {
					method: 'POST',
					body: JSON.stringify(payload),
				});
				notice = 'Merchandising rule created.';
			}
			editingRule = null;
			await loadAll();
		} catch (e: any) {
			error = e?.message ?? 'Failed to save merchandising rule';
		} finally {
			savingRule = false;
		}
	}

	async function deleteRule(rule: MerchRule) {
		if (!rule.id) return;
		deletingRuleId = rule.id;
		error = null;
		notice = null;
		try {
			await api.request(`/admin/search/merchandising/rules/${rule.id}`, { method: 'DELETE' });
			confirmDeleteRuleId = null;
			notice = 'Merchandising rule deleted.';
			await loadAll();
		} catch (e: any) {
			error = e?.message ?? 'Failed to delete merchandising rule';
		} finally {
			deletingRuleId = null;
		}
	}

	function openNewSynonym() {
		editingSynonym = {
			siteId,
			indexSlug: null,
			type: 'equivalent',
			sourceTerm: '',
			terms: [],
			enabled: true,
			notes: '',
		};
		synonymGlobal = false;
		synonymTermsText = '';
	}

	function openEditSynonym(syn: SynonymEntry) {
		editingSynonym = { ...syn, terms: [...syn.terms] };
		synonymGlobal = syn.siteId === 0;
		synonymTermsText = syn.terms.join(', ');
	}

	async function saveSynonym() {
		if (!editingSynonym) return;
		savingSynonym = true;
		error = null;
		notice = null;
		try {
			const terms = synonymTermsText
				.split(',')
				.map((t) => t.trim())
				.filter(Boolean);
			const payload = {
				...editingSynonym,
				siteId: isGlobalAdmin && synonymGlobal ? 0 : (editingSynonym.id ? editingSynonym.siteId : siteId),
				indexSlug: editingSynonym.indexSlug?.trim() || null,
				sourceTerm: editingSynonym.type === 'equivalent' ? null : (editingSynonym.sourceTerm?.trim() || null),
				notes: editingSynonym.notes?.trim() || null,
				terms,
			};
			if (editingSynonym.id) {
				await api.request(`/admin/search/merchandising/synonyms/${editingSynonym.id}`, {
					method: 'PUT',
					body: JSON.stringify(payload),
				});
				notice = 'Synonym updated.';
			} else {
				await api.request('/admin/search/merchandising/synonyms', {
					method: 'POST',
					body: JSON.stringify(payload),
				});
				notice = 'Synonym created.';
			}
			editingSynonym = null;
			await loadAll();
		} catch (e: any) {
			error = e?.message ?? 'Failed to save synonym';
		} finally {
			savingSynonym = false;
		}
	}

	async function deleteSynonym(syn: SynonymEntry) {
		if (!syn.id) return;
		deletingSynonymId = syn.id;
		error = null;
		notice = null;
		try {
			await api.request(`/admin/search/merchandising/synonyms/${syn.id}`, { method: 'DELETE' });
			confirmDeleteSynonymId = null;
			notice = 'Synonym deleted.';
			await loadAll();
		} catch (e: any) {
			error = e?.message ?? 'Failed to delete synonym';
		} finally {
			deletingSynonymId = null;
		}
	}

	async function runPreview() {
		if (!previewQuery.trim()) return;
		previewLoading = true;
		error = null;
		try {
			const params = new URLSearchParams({
				q: previewQuery.trim(),
				slug: previewSlug.trim() || 'frontend',
				mode: previewMode,
				limit: '20',
			});
			if (previewAt.trim()) {
				params.set('previewAt', previewAt.trim());
			}
			previewResult = await api.request(`/admin/search/merchandising/preview?${params.toString()}`);
		} catch (e: any) {
			error = e?.message ?? 'Preview query failed';
		} finally {
			previewLoading = false;
		}
	}

	onMount(loadAll);
</script>

<PageHeader
	title="Search Merchandising"
	description="Shape public search rankings with per-site synonyms, typo overrides, pinned/boosted/buried results, and scheduled banners."
/>

{#if notice}
	<div
		role="status"
		class="mb-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-200"
	>
		{notice}
	</div>
{/if}

{#if error}
	<ErrorBoundary message={error} onRetry={loadAll} />
{/if}

<div role="tablist" aria-label="Search merchandising sections" class="mb-6 flex gap-2 border-b border-border">
	<button
		type="button"
		role="tab"
		aria-selected={activeTab === 'rules'}
		class="px-4 py-2 text-sm font-medium {activeTab === 'rules' ? 'border-b-2 border-primary text-primary' : 'text-text-muted'}"
		onclick={() => (activeTab = 'rules')}
	>
		Query Rules ({rules.length})
	</button>
	<button
		type="button"
		role="tab"
		aria-selected={activeTab === 'synonyms'}
		class="px-4 py-2 text-sm font-medium {activeTab === 'synonyms' ? 'border-b-2 border-primary text-primary' : 'text-text-muted'}"
		onclick={() => (activeTab = 'synonyms')}
	>
		Synonyms &amp; Typos ({synonyms.length})
	</button>
	<button
		type="button"
		role="tab"
		aria-selected={activeTab === 'preview'}
		class="px-4 py-2 text-sm font-medium {activeTab === 'preview' ? 'border-b-2 border-primary text-primary' : 'text-text-muted'}"
		onclick={() => (activeTab = 'preview')}
	>
		Preview &amp; Explain
	</button>
</div>

{#if loading}
	<LoadingState label="Loading merchandising rules…" />
{:else if activeTab === 'rules'}
	<div role="tabpanel" aria-label="Query Rules">
		<div class="mb-4 flex items-center justify-between">
			<p class="text-sm text-text-muted">Rules are evaluated in priority order (lower number = higher priority) on non-admin indexes only.</p>
			<button type="button" class="admin-btn admin-btn-primary" onclick={openNewRule}>New Rule</button>
		</div>

		<div class="overflow-x-auto rounded-lg border border-border bg-surface">
			<table class="w-full text-left text-sm">
				<thead class="border-b border-border bg-surface-muted text-xs uppercase text-text-muted">
					<tr>
						<th class="px-4 py-2">Priority</th>
						<th class="px-4 py-2">Name</th>
						<th class="px-4 py-2">Match</th>
						<th class="px-4 py-2">Index</th>
						<th class="px-4 py-2">Status</th>
						<th class="px-4 py-2">Effects</th>
						<th class="px-4 py-2 text-right">Actions</th>
					</tr>
				</thead>
				<tbody>
					{#if rules.length === 0}
						<tr><td colspan="7" class="px-4 py-8 text-center text-text-muted">No merchandising rules configured yet.</td></tr>
					{:else}
						{#each rules as rule (rule.id)}
							{@const status = ruleStatus(rule)}
							<tr class="border-b border-border last:border-b-0">
								<td class="px-4 py-2 font-mono">{rule.priority}</td>
								<td class="px-4 py-2 font-medium">{rule.name}</td>
								<td class="px-4 py-2"><span class="rounded bg-surface-muted px-2 py-0.5 text-xs">{rule.matchType}</span> {rule.queryPattern}</td>
								<td class="px-4 py-2 text-text-muted">{rule.indexSlug ?? 'All non-admin'}</td>
								<td class="px-4 py-2"><span class="rounded px-2 py-0.5 text-xs font-medium {status.cls}">{status.label}</span></td>
								<td class="px-4 py-2 text-xs text-text-muted">
									{rule.targets.length} target(s){rule.bannerConfig ? ' + banner' : ''}
								</td>
								<td class="px-4 py-2 text-right space-x-2">
									{#if confirmDeleteRuleId === rule.id}
										<span class="text-xs text-text-muted">Delete?</span>
										<button
											type="button"
											class="text-rose-600 dark:text-rose-400 font-medium hover:underline"
											disabled={deletingRuleId === rule.id}
											onclick={() => deleteRule(rule)}
										>
											{deletingRuleId === rule.id ? 'Deleting…' : 'Confirm'}
										</button>
										<button type="button" class="text-text-muted hover:underline" onclick={() => (confirmDeleteRuleId = null)}>Cancel</button>
									{:else}
										<button type="button" class="text-primary hover:underline" onclick={() => openEditRule(rule)}>Edit</button>
										<button type="button" class="text-rose-600 dark:text-rose-400 hover:underline" onclick={() => (confirmDeleteRuleId = rule.id ?? null)}>Delete</button>
									{/if}
								</td>
							</tr>
						{/each}
					{/if}
				</tbody>
			</table>
		</div>

		{#if editingRule}
			<div class="mt-6 rounded-lg border border-border bg-surface p-6 space-y-4">
				<div class="flex items-center justify-between">
					<h3 class="text-base font-semibold">{editingRule.id ? 'Edit Rule' : 'Create Rule'}</h3>
					<button type="button" class="text-sm text-text-muted hover:underline" onclick={() => (editingRule = null)}>Cancel</button>
				</div>

				<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
					<label class="block text-sm">
						<span class="mb-1 block font-medium">Name</span>
						<input class="admin-input w-full" bind:value={editingRule.name} placeholder="Summer Sale Promo" />
					</label>
					<label class="block text-sm">
						<span class="mb-1 block font-medium">Index Slug</span>
						<input class="admin-input w-full" bind:value={editingRule.indexSlug} placeholder="frontend (blank = all non-admin)" />
					</label>
					<label class="block text-sm">
						<span class="mb-1 block font-medium">Priority</span>
						<input type="number" min="0" max="10000" class="admin-input w-full" bind:value={editingRule.priority} />
					</label>
				</div>

				<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
					<label class="block text-sm">
						<span class="mb-1 block font-medium">Match Type</span>
						<select class="admin-input w-full" bind:value={editingRule.matchType}>
							<option value="exact">Exact</option>
							<option value="contains">Contains</option>
							<option value="starts_with">Starts With</option>
							<option value="regex">Regex</option>
							<option value="all_queries">All Queries</option>
						</select>
					</label>
					<label class="block text-sm md:col-span-2">
						<span class="mb-1 block font-medium">Query Pattern</span>
						<input class="admin-input w-full" bind:value={editingRule.queryPattern} disabled={editingRule.matchType === 'all_queries'} placeholder="laptop" />
					</label>
				</div>

				<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
					<label class="block text-sm">
						<span class="mb-1 block font-medium">Starts At (UTC ISO-8601)</span>
						<input class="admin-input w-full" bind:value={editingRule.startsAt} placeholder="2026-12-26T00:00:00Z" />
					</label>
					<label class="block text-sm">
						<span class="mb-1 block font-medium">Ends At (UTC ISO-8601)</span>
						<input class="admin-input w-full" bind:value={editingRule.endsAt} placeholder="2027-01-31T23:59:59Z" />
					</label>
					<label class="flex items-center gap-2 pt-6 text-sm">
						<input type="checkbox" bind:checked={editingRule.enabled} />
						<span>Enabled</span>
					</label>
				</div>

				<div class="border-t border-border pt-4">
					<div class="mb-2 flex items-center justify-between">
						<span class="text-sm font-medium">Result Targets (Pin / Boost / Demote / Hide)</span>
						<button type="button" class="text-sm text-primary hover:underline" onclick={addTarget}>+ Add Target</button>
					</div>
					{#each editingRule.targets as target, i (target.id ?? `new-${i}`)}
						<div class="mb-2 grid grid-cols-1 gap-2 md:grid-cols-6 items-center">
							<select
								class="admin-input"
								aria-label={`Target ${i + 1} action`}
								bind:value={target.action}
								onchange={() => onTargetActionChange(target)}
							>
								<option value="pin">Pin</option>
								<option value="boost">Boost</option>
								<option value="demote">Demote</option>
								<option value="hide">Hide</option>
							</select>
							<input class="admin-input" aria-label={`Target ${i + 1} object type`} bind:value={target.objectType} placeholder="page" />
							<input type="number" min="1" class="admin-input" aria-label={`Target ${i + 1} object ID`} bind:value={target.objectId} placeholder="Object ID" />
							{#if target.action === 'pin'}
								<input type="number" min="1" max="50" class="admin-input" aria-label={`Target ${i + 1} pin position`} bind:value={target.position} placeholder="Slot 1-50" />
							{:else if target.action === 'boost' || target.action === 'demote'}
								<input
									type="number"
									step="0.05"
									class="admin-input"
									aria-label={`Target ${i + 1} weight`}
									bind:value={target.weight}
									placeholder={target.action === 'boost' ? '1.1-10.0' : '0.05-0.95'}
								/>
							{:else}
								<span class="text-xs text-text-muted px-2">Excluded</span>
							{/if}
							<button type="button" class="text-xs text-rose-600 dark:text-rose-400 hover:underline md:col-start-6" onclick={() => removeTarget(i)}>Remove</button>
						</div>
					{/each}
				</div>

				<div class="border-t border-border pt-4">
					<label class="flex items-center gap-2 text-sm font-medium mb-3">
						<input
							type="checkbox"
							bind:checked={hasBanner}
							onchange={() => {
								if (editingRule && hasBanner && !editingRule.bannerConfig) {
									editingRule.bannerConfig = { title: '', body: '', ctaLabel: '', ctaUrl: '', imageAssetId: null, placement: 'top', variant: 'promo' };
								}
							}}
						/>
						<span>Attach Scheduled Structured Banner</span>
					</label>
					{#if hasBanner && editingRule.bannerConfig}
						<div class="grid grid-cols-1 gap-3 md:grid-cols-2">
							<input class="admin-input" aria-label="Banner title" bind:value={editingRule.bannerConfig.title} placeholder="Banner title" />
							<input class="admin-input" aria-label="Banner description" bind:value={editingRule.bannerConfig.body} placeholder="Plain-text description (optional)" />
							<input class="admin-input" aria-label="Banner CTA label" bind:value={editingRule.bannerConfig.ctaLabel} placeholder="CTA label (optional)" />
							<input class="admin-input" aria-label="Banner CTA URL" bind:value={editingRule.bannerConfig.ctaUrl} placeholder="/promo or https://..." />
							<input type="number" min="1" class="admin-input" aria-label="Banner DAM image asset ID" bind:value={editingRule.bannerConfig.imageAssetId} placeholder="Image Asset ID (optional)" />
							<div class="flex gap-2">
								<select class="admin-input w-1/2" aria-label="Banner placement" bind:value={editingRule.bannerConfig.placement}>
									<option value="top">Top</option>
									<option value="sidebar">Sidebar</option>
									<option value="inline">Inline</option>
								</select>
								<select class="admin-input w-1/2" aria-label="Banner variant" bind:value={editingRule.bannerConfig.variant}>
									<option value="promo">Promo</option>
									<option value="info">Info</option>
									<option value="accent">Accent</option>
									<option value="warning">Warning</option>
								</select>
							</div>
						</div>
					{/if}
				</div>

				<div class="flex justify-end gap-2 pt-2">
					<button type="button" class="admin-btn" onclick={() => (editingRule = null)}>Cancel</button>
					<button type="button" class="admin-btn admin-btn-primary" disabled={savingRule} onclick={saveRule}>
						{savingRule ? 'Saving…' : 'Save Rule'}
					</button>
				</div>
			</div>
		{/if}
	</div>
{:else if activeTab === 'synonyms'}
	<div role="tabpanel" aria-label="Synonyms and Typos">
		<div class="mb-4 flex items-center justify-between">
			<p class="text-sm text-text-muted">Site-specific synonyms override global (site_id = 0) entries sharing the same source term.</p>
			<button type="button" class="admin-btn admin-btn-primary" onclick={openNewSynonym}>New Synonym</button>
		</div>

		<div class="overflow-x-auto rounded-lg border border-border bg-surface">
			<table class="w-full text-left text-sm">
				<thead class="border-b border-border bg-surface-muted text-xs uppercase text-text-muted">
					<tr>
						<th class="px-4 py-2">Scope</th>
						<th class="px-4 py-2">Type</th>
						<th class="px-4 py-2">Source</th>
						<th class="px-4 py-2">Terms</th>
						<th class="px-4 py-2">Status</th>
						<th class="px-4 py-2 text-right">Actions</th>
					</tr>
				</thead>
				<tbody>
					{#if synonyms.length === 0}
						<tr><td colspan="6" class="px-4 py-8 text-center text-text-muted">No synonyms or typo overrides configured yet.</td></tr>
					{:else}
						{#each synonyms as syn (syn.id)}
							{@const canEdit = syn.siteId !== 0 || isGlobalAdmin}
							<tr class="border-b border-border last:border-b-0">
								<td class="px-4 py-2 text-xs text-text-muted">{syn.siteId === 0 ? 'Global' : `Site #${syn.siteId}`}</td>
								<td class="px-4 py-2"><span class="rounded bg-surface-muted px-2 py-0.5 text-xs">{syn.type}</span></td>
								<td class="px-4 py-2 font-mono text-xs">{syn.sourceTerm ?? '—'}</td>
								<td class="px-4 py-2">{syn.terms.join(', ')}</td>
								<td class="px-4 py-2">{syn.enabled ? 'Enabled' : 'Disabled'}</td>
								<td class="px-4 py-2 text-right space-x-2">
									{#if canEdit}
										{#if confirmDeleteSynonymId === syn.id}
											<span class="text-xs text-text-muted">Delete?</span>
											<button
												type="button"
												class="text-rose-600 dark:text-rose-400 font-medium hover:underline"
												disabled={deletingSynonymId === syn.id}
												onclick={() => deleteSynonym(syn)}
											>
												{deletingSynonymId === syn.id ? 'Deleting…' : 'Confirm'}
											</button>
											<button type="button" class="text-text-muted hover:underline" onclick={() => (confirmDeleteSynonymId = null)}>Cancel</button>
										{:else}
											<button type="button" class="text-primary hover:underline" onclick={() => openEditSynonym(syn)}>Edit</button>
											<button type="button" class="text-rose-600 dark:text-rose-400 hover:underline" onclick={() => (confirmDeleteSynonymId = syn.id ?? null)}>Delete</button>
										{/if}
									{:else}
										<span class="text-xs text-text-muted">Read-only</span>
									{/if}
								</td>
							</tr>
						{/each}
					{/if}
				</tbody>
			</table>
		</div>

		{#if editingSynonym}
			<div class="mt-6 rounded-lg border border-border bg-surface p-6 space-y-4">
				<div class="flex items-center justify-between">
					<h3 class="text-base font-semibold">{editingSynonym.id ? 'Edit Synonym' : 'Create Synonym'}</h3>
					<button type="button" class="text-sm text-text-muted hover:underline" onclick={() => (editingSynonym = null)}>Cancel</button>
				</div>
				<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
					<label class="block text-sm">
						<span class="mb-1 block font-medium">Type</span>
						<select class="admin-input w-full" bind:value={editingSynonym.type}>
							<option value="equivalent">Equivalent (Two-way)</option>
							<option value="one_way">One-way Expansion</option>
							<option value="typo_override">Typo Override</option>
						</select>
					</label>
					{#if editingSynonym.type !== 'equivalent'}
						<label class="block text-sm">
							<span class="mb-1 block font-medium">Source Term</span>
							<input class="admin-input w-full" bind:value={editingSynonym.sourceTerm} placeholder="teh" />
						</label>
					{/if}
					<label class="block text-sm">
						<span class="mb-1 block font-medium">Index Slug (optional)</span>
						<input class="admin-input w-full" bind:value={editingSynonym.indexSlug} placeholder="All non-admin" />
					</label>
				</div>
				<label class="block text-sm">
					<span class="mb-1 block font-medium">Terms (comma-separated)</span>
					<input class="admin-input w-full" bind:value={synonymTermsText} placeholder={editingSynonym.type === 'typo_override' ? 'canonical term' : 'laptop, notebook, ultrabook'} />
				</label>
				<label class="block text-sm">
					<span class="mb-1 block font-medium">Notes (optional)</span>
					<input class="admin-input w-full" bind:value={editingSynonym.notes} placeholder="Reason or editorial context" />
				</label>
				<div class="flex flex-wrap gap-6 text-sm">
					<label class="flex items-center gap-2">
						<input type="checkbox" bind:checked={editingSynonym.enabled} />
						<span>Enabled</span>
					</label>
					{#if isGlobalAdmin && !editingSynonym.id}
						<label class="flex items-center gap-2">
							<input type="checkbox" bind:checked={synonymGlobal} />
							<span>Global fallback (all sites, site_id = 0)</span>
						</label>
					{/if}
				</div>
				<div class="flex justify-end gap-2">
					<button type="button" class="admin-btn" onclick={() => (editingSynonym = null)}>Cancel</button>
					<button type="button" class="admin-btn admin-btn-primary" disabled={savingSynonym} onclick={saveSynonym}>
						{savingSynonym ? 'Saving…' : 'Save Synonym'}
					</button>
				</div>
			</div>
		{/if}
	</div>
{:else}
	<div role="tabpanel" aria-label="Preview and Explain">
		<div class="rounded-lg border border-border bg-surface p-4 mb-6">
			<form class="grid grid-cols-1 gap-3 md:grid-cols-5 items-end" onsubmit={(e) => { e.preventDefault(); runPreview(); }}>
				<label class="block text-sm md:col-span-2">
					<span class="mb-1 block font-medium">Test Query</span>
					<input class="admin-input w-full" bind:value={previewQuery} placeholder="Enter search query…" />
				</label>
				<label class="block text-sm">
					<span class="mb-1 block font-medium">Index / Mode</span>
					<div class="flex gap-2">
						<input class="admin-input w-1/2" aria-label="Preview index slug" bind:value={previewSlug} placeholder="frontend" />
						<select class="admin-input w-1/2" aria-label="Preview search mode" bind:value={previewMode}>
							<option value="hybrid">Hybrid</option>
							<option value="lexical">Lexical</option>
							<option value="semantic">Semantic</option>
						</select>
					</div>
				</label>
				<label class="block text-sm">
					<span class="mb-1 block font-medium">Preview At (UTC, optional)</span>
					<input class="admin-input w-full" bind:value={previewAt} placeholder="2026-12-30T12:00:00Z" />
				</label>
				<button type="submit" class="admin-btn admin-btn-primary" disabled={previewLoading}>
					{previewLoading ? 'Running…' : 'Simulate'}
				</button>
			</form>
			<p class="mt-2 text-xs text-text-muted">Simulates anonymous public visitor visibility (enforcing DAM grants, expiry, and section ACLs).</p>
		</div>

		{#if previewResult}
			{#if previewResult.rewrittenQuery}
				<div class="mb-4 rounded-md border border-sky-200 bg-sky-50 px-4 py-2 text-sm text-sky-900 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-200">
					Showing results for <strong>{previewResult.rewrittenQuery}</strong> (rewritten from <em>{previewResult.query}</em>)
				</div>
			{/if}

			{#if previewResult.banners?.length}
				<div class="mb-4 space-y-2">
					{#each previewResult.banners as banner (banner.ruleId ?? banner.title)}
						{@const href = safeHref(banner.ctaUrl)}
						<div class="rounded-lg border border-amber-200 bg-amber-50 p-4 dark:border-amber-800 dark:bg-amber-950/50">
							<div class="font-semibold text-amber-950 dark:text-amber-100">{banner.title}</div>
							{#if banner.body}<p class="mt-1 text-sm text-amber-900 dark:text-amber-200">{banner.body}</p>{/if}
							{#if href}
								<a
									{href}
									rel={isExternalHref(href) ? 'noopener noreferrer' : undefined}
									class="mt-2 inline-block text-sm font-medium text-primary underline"
								>
									{banner.ctaLabel ?? 'Learn more'}
								</a>
							{/if}
						</div>
					{/each}
				</div>
			{/if}

			<div class="mb-4 text-sm text-text-muted">
				{previewResult.total} total hit(s) in {previewResult.elapsedMs}ms · mode: <strong>{previewResult.mode}</strong>
			</div>

			<div class="space-y-2 mb-6">
				{#each previewResult.hits ?? [] as hit, idx (`${hit.type}:${hit.id}`)}
					<div class="rounded-md border border-border bg-surface p-3 flex items-center justify-between">
						<div>
							<span class="mr-2 font-mono text-xs text-text-muted">#{idx + 1}</span>
							<span class="font-medium">{hit.data?.title || hit.data?.name || `${hit.type} #${hit.id}`}</span>
							<span class="ml-2 text-xs text-text-muted">({hit.type} #{hit.id})</span>
							{#if hit.pinned}
								<span class="ml-2 rounded bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-800 dark:bg-indigo-900/50 dark:text-indigo-200">Pinned</span>
							{/if}
						</div>
						<div class="font-mono text-xs text-text-muted">score: {Number(hit.rank ?? 0).toFixed(4)}</div>
					</div>
				{/each}
			</div>

			{#if previewResult.merchandising}
				<details class="rounded-lg border border-border bg-surface-muted p-4">
					<summary class="cursor-pointer text-sm font-medium">Explain Diagnostics</summary>
					<pre class="mt-3 overflow-x-auto text-xs">{JSON.stringify(previewResult.merchandising, null, 2)}</pre>
				</details>
			{/if}
		{/if}
	</div>
{/if}
