<script lang="ts">
	import { onMount } from 'svelte';
	import { PipelineLinkCard } from '@iikiti/admin';

	interface ApiClientLike {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: unknown) => Promise<any>;
		put: (path: string, body?: unknown) => Promise<any>;
		delete: (path: string) => Promise<any>;
	}

	let { api }: { api?: ApiClientLike } = $props();

	interface PopupMetrics {
		impressions: number;
		dismissals: number;
		clicks: number;
		conversions: number;
		conversionRate: number;
	}

	interface LinkedPipeline {
		id: number;
		slug: string;
		name: string;
		executionMode: string;
		enabled: boolean;
	}

	interface PopupItem {
		id: number;
		slug: string;
		title: string;
		type: 'announcement_bar' | 'slide_in' | 'modal';
		placement: string;
		purpose: 'necessary' | 'promotional';
		priority: number;
		isPublished: boolean;
		trigger: Record<string, unknown>;
		targeting: Record<string, unknown>;
		frequencyCap: Record<string, unknown>;
		display: Record<string, unknown>;
		experimentId: number | null;
		pipelineSlug: string | null;
		linkedPipeline: LinkedPipeline | null;
		startAt: string | null;
		endAt: string | null;
		editorUrl: string;
		metrics: PopupMetrics;
	}

	const PLACEMENTS_BY_TYPE: Record<PopupItem['type'], Array<{ value: string; label: string }>> = {
		announcement_bar: [
			{ value: 'top_bar', label: 'Top Bar' },
			{ value: 'bottom_bar', label: 'Bottom Bar' },
		],
		slide_in: [
			{ value: 'bottom_right', label: 'Bottom Right' },
			{ value: 'bottom_left', label: 'Bottom Left' },
			{ value: 'top_right', label: 'Top Right' },
		],
		modal: [
			{ value: 'center_modal', label: 'Center Modal' },
		],
	};

	const TYPE_LABELS: Record<PopupItem['type'], string> = {
		announcement_bar: 'Announcement Bar',
		slide_in: 'Slide-In',
		modal: 'Conversion Modal',
	};

	const PLACEMENT_LABELS: Record<string, string> = {
		top_bar: 'Top Bar',
		bottom_bar: 'Bottom Bar',
		bottom_right: 'Bottom Right',
		bottom_left: 'Bottom Left',
		top_right: 'Top Right',
		center_modal: 'Center Modal',
	};

	let items = $state<PopupItem[]>([]);
	let loading = $state(true);
	let error = $state<string | null>(null);
	let busyId = $state<number | null>(null);
	let confirmDelete = $state<PopupItem | null>(null);
	let divergencePrompt = $state<{ itemId: number; message: string } | null>(null);
	let filterType = $state('');
	let filterPurpose = $state('');
	let experimentsAvailable = $state(false);
	let availableExperiments = $state<Array<{ id: number; slug: string; name: string; status: string }>>([]);

	let showForm = $state(false);
	let editingId = $state<number | null>(null);
	let formTitle = $state('');
	let formSlug = $state('');
	let slugTouched = $state(false);
	let formType = $state<PopupItem['type']>('announcement_bar');
	let formPlacement = $state('top_bar');
	let formPurpose = $state<'necessary' | 'promotional'>('promotional');
	let formPriority = $state(100);
	let formTriggerMode = $state('immediate');
	let formScrollPercent = $state(50);
	let formDelaySeconds = $state(5);
	let formSelector = $state('');
	let formMaxImpressions = $state(3);
	let formWindowHours = $state(24);
	let formCooldownHours = $state(24);
	let formSuppressAfterConversion = $state(true);
	let formCapScope = $state<'site' | 'page'>('site');
	let formStartAt = $state('');
	let formEndAt = $state('');
	let formExperimentId = $state<string>('');
	let formSyncPipeline = $state(true);
	let saving = $state(false);

	let allowedPlacements = $derived(PLACEMENTS_BY_TYPE[formType] ?? PLACEMENTS_BY_TYPE.announcement_bar);

	function handleTypeChange() {
		const valid = allowedPlacements.map((p) => p.value);
		if (!valid.includes(formPlacement)) {
			formPlacement = valid[0] ?? 'top_bar';
		}
	}

	function handleTitleInput() {
		if (!editingId && !slugTouched) {
			formSlug = formTitle
				.toLowerCase()
				.replace(/[^a-z0-9]+/g, '-')
				.replace(/^-+|-+$/g, '')
				.slice(0, 128);
		}
	}

	function apiPath(path: string): string {
		return path;
	}

	async function loadCampaigns() {
		loading = true;
		error = null;
		try {
			const params = new URLSearchParams();
			if (filterType) params.set('type', filterType);
			if (filterPurpose) params.set('purpose', filterPurpose);
			const qs = params.toString() ? `?${params.toString()}` : '';
			if (!api) throw new Error('API client is unavailable.');
			const data = await api.get(apiPath(`/admin/popups${qs}`));
			items = data.items ?? [];
			experimentsAvailable = Boolean(data.experimentsAvailable);
			availableExperiments = data.availableExperiments ?? [];
		} catch (e) {
			error = e instanceof Error ? e.message : 'Unable to load popups.';
		} finally {
			loading = false;
		}
	}

	function openCreate() {
		editingId = null;
		formTitle = '';
		formSlug = '';
		slugTouched = false;
		formType = 'announcement_bar';
		formPlacement = 'top_bar';
		formPurpose = 'promotional';
		formPriority = 100;
		formTriggerMode = 'immediate';
		formScrollPercent = 50;
		formDelaySeconds = 5;
		formSelector = '';
		formMaxImpressions = 3;
		formWindowHours = 24;
		formCooldownHours = 24;
		formSuppressAfterConversion = true;
		formCapScope = 'site';
		formStartAt = '';
		formEndAt = '';
		formExperimentId = '';
		formSyncPipeline = true;
		divergencePrompt = null;
		showForm = true;
	}

	function openEdit(item: PopupItem) {
		editingId = item.id;
		formTitle = item.title;
		formSlug = item.slug;
		slugTouched = true;
		formType = item.type;
		formPlacement = item.placement;
		formPurpose = item.purpose;
		formPriority = item.priority;
		formTriggerMode = String(item.trigger?.mode ?? 'immediate');
		formScrollPercent = Number(item.trigger?.scrollPercent ?? 50);
		formDelaySeconds = Number(item.trigger?.delaySeconds ?? 5);
		formSelector = String(item.trigger?.selector ?? '');
		formMaxImpressions = Number(item.frequencyCap?.maxImpressions ?? 0);
		formWindowHours = Number(item.frequencyCap?.windowHours ?? 24);
		formCooldownHours = Number(item.frequencyCap?.cooldownHoursAfterDismiss ?? 24);
		formSuppressAfterConversion = item.frequencyCap?.suppressAfterConversion !== false;
		formCapScope = item.frequencyCap?.capScope === 'page' ? 'page' : 'site';
		formStartAt = item.startAt ? item.startAt.slice(0, 16) : '';
		formEndAt = item.endAt ? item.endAt.slice(0, 16) : '';
		formExperimentId = item.experimentId ? String(item.experimentId) : '';
		formSyncPipeline = false;
		divergencePrompt = null;
		showForm = true;
	}

	async function saveCampaign(e?: Event) {
		e?.preventDefault();
		if (!api) return;
		saving = true;
		error = null;
		try {
			const body = {
				title: formTitle,
				slug: formSlug,
				type: formType,
				placement: formPlacement,
				purpose: formPurpose,
				priority: Number(formPriority),
				trigger: {
					mode: formTriggerMode,
					scrollPercent: Number(formScrollPercent),
					delaySeconds: Number(formDelaySeconds),
					selector: formSelector.trim(),
				},
				frequencyCap: {
					maxImpressions: Number(formMaxImpressions),
					windowHours: Number(formWindowHours),
					cooldownHoursAfterDismiss: Number(formCooldownHours),
					suppressAfterConversion: formSuppressAfterConversion,
					capScope: formCapScope,
				},
				startAt: formStartAt ? new Date(formStartAt).toISOString() : null,
				endAt: formEndAt ? new Date(formEndAt).toISOString() : null,
				experimentId: formExperimentId ? Number(formExperimentId) : null,
				syncPipeline: formSyncPipeline,
			};
			const data = editingId
				? await api.put(apiPath(`/admin/popups/${editingId}`), body)
				: await api.post(apiPath('/admin/popups'), body);

			if (data?.pipelineSync?.divergenceDetected) {
				divergencePrompt = {
					itemId: data.item?.id ?? editingId,
					message: data.pipelineSync.errors?.[0] ?? 'Linked pipeline was modified manually. Overwrite it?',
				};
			} else {
				showForm = false;
			}
			await loadCampaigns();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Unable to save campaign.';
		} finally {
			saving = false;
		}
	}

	async function forceSyncPipeline(itemId: number) {
		if (!api) return;
		busyId = itemId;
		error = null;
		try {
			await api.post(apiPath(`/admin/popups/${itemId}/sync-pipeline`), { forceOverwrite: true });
			divergencePrompt = null;
			showForm = false;
			await loadCampaigns();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to overwrite pipeline.';
		} finally {
			busyId = null;
		}
	}

	async function togglePublish(item: PopupItem) {
		if (!api) return;
		busyId = item.id;
		error = null;
		try {
			const action = item.isPublished ? 'unpublish' : 'publish';
			await api.post(apiPath(`/admin/popups/${item.id}/${action}`));
			await loadCampaigns();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Unable to update publish state.';
		} finally {
			busyId = null;
		}
	}

	async function duplicateCampaign(item: PopupItem) {
		if (!api) return;
		busyId = item.id;
		error = null;
		try {
			await api.post(apiPath(`/admin/popups/${item.id}/duplicate`));
			await loadCampaigns();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Unable to duplicate campaign.';
		} finally {
			busyId = null;
		}
	}

	async function executeDelete(item: PopupItem) {
		if (!api) return;
		busyId = item.id;
		error = null;
		try {
			await api.delete(apiPath(`/admin/popups/${item.id}`));
			confirmDelete = null;
			await loadCampaigns();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Unable to delete campaign.';
		} finally {
			busyId = null;
		}
	}

	onMount(() => {
		void loadCampaigns();
	});
</script>

<div class="popups-admin">
	<header class="popups-header">
		<div>
			<h1>Popups &amp; Banners</h1>
			<p class="subtitle">Block-editor-authored announcement bars, slide-ins, and conversion modals.</p>
		</div>
		<button type="button" class="admin-btn admin-btn-primary" onclick={openCreate}>New Campaign</button>
	</header>

	<div class="filters">
		<label>
			Type
			<select bind:value={filterType} onchange={() => loadCampaigns()}>
				<option value="">All types</option>
				<option value="announcement_bar">Announcement Bar</option>
				<option value="slide_in">Slide-In</option>
				<option value="modal">Conversion Modal</option>
			</select>
		</label>
		<label>
			Purpose
			<select bind:value={filterPurpose} onchange={() => loadCampaigns()}>
				<option value="">All purposes</option>
				<option value="promotional">Promotional</option>
				<option value="necessary">Necessary</option>
			</select>
		</label>
	</div>

	{#if error}
		<div class="alert-error" role="alert">{error}</div>
	{/if}

	{#if divergencePrompt}
		<div class="alert-warn" role="alert">
			<p>{divergencePrompt.message}</p>
			<div class="actions">
				<button type="button" class="admin-btn admin-btn-danger" disabled={busyId === divergencePrompt.itemId} onclick={() => forceSyncPipeline(divergencePrompt!.itemId)}>
					Overwrite Pipeline
				</button>
				<button type="button" class="admin-btn" onclick={() => { divergencePrompt = null; showForm = false; }}>
					Keep Custom Pipeline
				</button>
			</div>
		</div>
	{/if}

	{#if confirmDelete}
		<div class="alert-warn" role="alertdialog" aria-label="Confirm deletion">
			<p>Delete popup campaign <strong>{confirmDelete.title || confirmDelete.slug}</strong>?</p>
			<div class="actions">
				<button type="button" class="admin-btn admin-btn-danger" disabled={busyId === confirmDelete.id} onclick={() => executeDelete(confirmDelete!)}>
					Delete Campaign
				</button>
				<button type="button" class="admin-btn" onclick={() => (confirmDelete = null)}>Cancel</button>
			</div>
		</div>
	{/if}

	{#if showForm}
		<form class="card form-panel" onsubmit={saveCampaign}>
			<h2>{editingId ? 'Edit Campaign' : 'Create Campaign'}</h2>
			<div class="grid">
				<label>Title <input type="text" required bind:value={formTitle} oninput={handleTitleInput} placeholder="Spring Sale Banner" /></label>
				<label>Slug <input type="text" required pattern="^[a-z0-9][a-z0-9_-]&#123;0,127&#125;$" bind:value={formSlug} oninput={() => (slugTouched = true)} placeholder="spring-sale" /></label>
				<label>
					Type
					<select bind:value={formType} onchange={handleTypeChange}>
						<option value="announcement_bar">Announcement Bar</option>
						<option value="slide_in">Slide-In</option>
						<option value="modal">Conversion Modal</option>
					</select>
				</label>
				<label>
					Placement
					<select bind:value={formPlacement}>
						{#each allowedPlacements as opt}
							<option value={opt.value}>{opt.label}</option>
						{/each}
					</select>
				</label>
				<label>
					Purpose (Consent Tier)
					<select bind:value={formPurpose}>
						<option value="promotional">Promotional (Marketing Consent)</option>
						<option value="necessary">Necessary (Site Notice)</option>
					</select>
				</label>
				<label>Priority <input type="number" min="0" max="10000" bind:value={formPriority} /></label>
				<label>
					Quick Trigger
					<select bind:value={formTriggerMode}>
						<option value="immediate">Immediate (Page Load)</option>
						<option value="scroll_depth">Scroll Depth</option>
						<option value="exit_intent">Exit Intent</option>
						<option value="time_on_page">Time on Page</option>
						<option value="element_visible">Element Visible</option>
						<option value="first_interaction">First Interaction</option>
					</select>
				</label>
				{#if formTriggerMode === 'scroll_depth'}
					<label>Scroll % <input type="number" min="1" max="100" bind:value={formScrollPercent} /></label>
				{/if}
				{#if formTriggerMode === 'time_on_page'}
					<label>Delay (s) <input type="number" min="0" max="3600" bind:value={formDelaySeconds} /></label>
				{/if}
				{#if formTriggerMode === 'element_visible'}
					<label>CSS Selector <input type="text" bind:value={formSelector} placeholder="#pricing" /></label>
				{/if}
				<label>Start At <input type="datetime-local" bind:value={formStartAt} /></label>
				<label>End At <input type="datetime-local" bind:value={formEndAt} /></label>
				<label>Max Impressions <input type="number" min="0" bind:value={formMaxImpressions} /></label>
				<label>Window (hours) <input type="number" min="0" bind:value={formWindowHours} /></label>
				<label>Dismiss Cooldown (hours) <input type="number" min="0" bind:value={formCooldownHours} /></label>
				<label>
					Cap Scope
					<select bind:value={formCapScope}>
						<option value="site">Site-wide</option>
						<option value="page">Per page</option>
					</select>
				</label>
				{#if experimentsAvailable}
					<label>
						Experiment (optional)
						<select bind:value={formExperimentId}>
							<option value="">None</option>
							{#each availableExperiments as exp}
								<option value={String(exp.id)}>{exp.name} ({exp.status})</option>
							{/each}
						</select>
					</label>
				{/if}
			</div>
			<label class="checkbox-row">
				<input type="checkbox" bind:checked={formSuppressAfterConversion} />
				Suppress after conversion
			</label>
			<label class="checkbox-row">
				<input type="checkbox" bind:checked={formSyncPipeline} />
				Sync Quick Trigger to Visual Pipelines
			</label>
			<div class="actions">
				<button type="submit" class="admin-btn admin-btn-primary" disabled={saving}>
					{saving ? 'Saving…' : 'Save Campaign'}
				</button>
				<button type="button" class="admin-btn" onclick={() => (showForm = false)}>Cancel</button>
			</div>
		</form>
	{/if}

	{#if loading}
		<p class="subtitle">Loading campaigns…</p>
	{:else if items.length === 0}
		<p class="subtitle">No popup campaigns yet. Create one to get started.</p>
	{:else}
		<div class="table-wrap">
			<table class="popups-table">
				<thead>
					<tr>
						<th>Campaign</th>
						<th>Type / Placement</th>
						<th>Purpose</th>
						<th>Status</th>
						<th>Pipeline</th>
						<th>Impressions (30d)</th>
						<th>Conversions (30d)</th>
						<th>Actions</th>
					</tr>
				</thead>
				<tbody>
					{#each items as item (item.id)}
						<tr>
							<td>
								<strong>{item.title || item.slug}</strong>
								<div class="subtitle">{item.slug}</div>
							</td>
							<td>{TYPE_LABELS[item.type] ?? item.type} · {PLACEMENT_LABELS[item.placement] ?? item.placement}</td>
							<td><span class="badge">{item.purpose}</span></td>
							<td>{item.isPublished ? 'Published' : 'Draft'}</td>
							<td>
								{#if item.linkedPipeline}
									<PipelineLinkCard
										pipelineId={item.linkedPipeline.id}
										name={item.linkedPipeline.name}
										executionMode={item.linkedPipeline.executionMode}
									/>
								{:else}
									<span class="subtitle">None</span>
								{/if}
							</td>
							<td>{item.metrics.impressions}</td>
							<td>{item.metrics.conversions} ({item.metrics.conversionRate}%)</td>
							<td class="row-actions">
								<a class="admin-btn admin-btn-sm" href={item.editorUrl} target="_blank" rel="noopener noreferrer" aria-label="Edit Content for {item.title || item.slug} (opens in new tab)">Edit Content ↗</a>
								<button type="button" class="admin-btn admin-btn-sm" disabled={busyId === item.id} onclick={() => openEdit(item)}>Configure</button>
								<button type="button" class="admin-btn admin-btn-sm" disabled={busyId === item.id} onclick={() => togglePublish(item)}>
									{item.isPublished ? 'Unpublish' : 'Publish'}
								</button>
								<button type="button" class="admin-btn admin-btn-sm" disabled={busyId === item.id} onclick={() => duplicateCampaign(item)}>Duplicate</button>
								<button type="button" class="admin-btn admin-btn-sm admin-btn-danger" disabled={busyId === item.id} onclick={() => (confirmDelete = item)}>Delete</button>
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</div>
	{/if}
</div>

<style>
	.popups-admin { display: flex; flex-direction: column; gap: 1rem; color: var(--text, inherit); }
	.popups-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; }
	.filters { display: flex; gap: 1rem; flex-wrap: wrap; }
	.subtitle { color: var(--text-muted, #64748b); font-size: 0.875rem; margin: 0; }
	.card { border: 1px solid var(--border, #cbd5e1); border-radius: 0.5rem; padding: 1rem; background: var(--surface, transparent); }
	.grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 0.75rem; margin-bottom: 0.75rem; }
	label { display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.85rem; }
	.checkbox-row { flex-direction: row; align-items: center; gap: 0.5rem; margin-bottom: 0.5rem; }
	.actions, .row-actions { display: flex; gap: 0.5rem; flex-wrap: wrap; align-items: center; }
	.table-wrap { overflow-x: auto; }
	.popups-table { width: 100%; border-collapse: collapse; min-width: 720px; }
	.popups-table th, .popups-table td { text-align: left; padding: 0.6rem; border-bottom: 1px solid var(--border, #cbd5e1); vertical-align: middle; }
	.badge { font-size: 0.75rem; padding: 0.15rem 0.45rem; border-radius: 999px; border: 1px solid var(--border, #cbd5e1); }
	.alert-error { color: #b91c1c; border: 1px solid #f87171; background: color-mix(in srgb, #ef4444 10%, transparent); padding: 0.75rem; border-radius: 0.375rem; }
	.alert-warn { border: 1px solid #f59e0b; background: color-mix(in srgb, #f59e0b 10%, transparent); padding: 0.75rem; border-radius: 0.375rem; display: flex; flex-direction: column; gap: 0.5rem; }
</style>
