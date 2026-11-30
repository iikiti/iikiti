<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import PageHeader from '$components/PageHeader.svelte';

	interface FieldDef {
		name: string;
		label: string;
		type: string;
		required: boolean;
		localized: boolean;
		searchable: boolean;
		filterable: boolean;
		sortable: boolean;
		options?: string[];
		optionsText?: string;
	}

	interface ContentTypeItem {
		id: number;
		slug: string;
		logicalType: string;
		label: string;
		pluralLabel: string;
		hasPublicRoutes: boolean;
		routePrefix: string | null;
		isPublishable: boolean;
		schemaVersion: number;
		fields: FieldDef[];
		isGlobal: boolean;
	}

	let { api }: { api: ApiClient } = $props();

	let items = $state<ContentTypeItem[]>([]);
	let fieldTypes = $state<string[]>(['text', 'textarea', 'richtext', 'number', 'boolean', 'date', 'email', 'url', 'select']);
	let loading = $state(true);
	let saving = $state(false);
	let error = $state('');
	let notice = $state('');

	let creating = $state<{
		label: string;
		slug: string;
		hasPublicRoutes: boolean;
		routePrefix: string;
		fields: FieldDef[];
	} | null>(null);

	async function load() {
		loading = true;
		error = '';
		try {
			const res = await api.get<{ items?: ContentTypeItem[]; fieldTypes?: string[] }>('/admin/content-types');
			items = Array.isArray(res?.items) ? res.items : [];
			if (Array.isArray(res?.fieldTypes)) fieldTypes = res.fieldTypes;
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to load content types';
		} finally {
			loading = false;
		}
	}

	function startNew() {
		creating = {
			label: '',
			slug: '',
			hasPublicRoutes: true,
			routePrefix: '',
			fields: [{ name: 'summary', label: 'Summary', type: 'textarea', required: false, localized: true, searchable: true, filterable: false, sortable: false }],
		};
	}

	function addField() {
		if (!creating) return;
		creating.fields = [
			...creating.fields,
			{ name: '', label: '', type: 'text', required: false, localized: false, searchable: false, filterable: false, sortable: false },
		];
	}

	function notifyScreensChanged() {
		if (typeof window !== 'undefined') {
			window.dispatchEvent(new CustomEvent('iikiti:admin:refresh-screens'));
		}
	}

	async function save(event: SubmitEvent) {
		event.preventDefault();
		if (!creating || saving) return;
		saving = true;
		error = '';
		notice = '';
		try {
			const payload = {
				...$state.snapshot(creating),
				fields: creating.fields.map((f) => {
					const out: Record<string, unknown> = {
						name: f.name,
						label: f.label,
						type: f.type,
						required: f.required,
						localized: f.localized,
						searchable: f.localized ? f.searchable : false,
						filterable: f.filterable,
						sortable: f.localized ? f.sortable : false,
					};
					if (f.type === 'select' || f.type === 'multiselect') {
						out.options = (f.optionsText ?? '')
							.split(',')
							.map((s) => s.trim())
							.filter(Boolean);
					}
					return out;
				}),
			};
			await api.post('/admin/content-types', payload);
			notice = 'Content type created.';
			creating = null;
			notifyScreensChanged();
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to create content type';
		} finally {
			saving = false;
		}
	}

	async function remove(item: ContentTypeItem) {
		if (!window.confirm(`Delete content type "${item.label}"?`)) return;
		error = '';
		notice = '';
		try {
			await api.delete(`/admin/content-types/${item.id}`);
			notice = 'Content type deleted.';
			notifyScreensChanged();
			await load();
		} catch (err: any) {
			if (err?.status === 409) {
				if (!window.confirm(`${err.message}\n\nDelete all entries and content type anyway?`)) {
					return;
				}
				try {
					await api.delete(`/admin/content-types/${item.id}?force=1`);
					notice = 'Content type deleted.';
					notifyScreensChanged();
					await load();
				} catch (forceErr) {
					error = forceErr instanceof Error ? forceErr.message : 'Delete failed';
				}
				return;
			}
			error = err instanceof Error ? err.message : 'Delete failed';
		}
	}

	onMount(() => {
		void load();
	});
</script>

<div class="iikiti-admin-page">
	<PageHeader title="Custom Content Types" description="Define structured content types and field schemas without writing PHP." />

	{#if error}
		<div class="iikiti-admin-banner iikiti-admin-banner--error" role="alert">{error}</div>
	{/if}
	{#if notice}
		<div class="iikiti-admin-banner iikiti-admin-banner--info" role="status">{notice}</div>
	{/if}

	<div style="margin-bottom:16px;">
		<button type="button" class="iikiti-btn iikiti-btn--primary" onclick={startNew}>+ New Content Type</button>
	</div>

	{#if creating}
		<form class="iikiti-admin-card" style="padding:16px;margin-bottom:16px;display:flex;flex-direction:column;gap:12px;" onsubmit={save}>
			<h2>New Content Type</h2>
			<label><span>Label</span><input type="text" bind:value={creating.label} placeholder="Case Study" required /></label>
			<label><span>Slug (snake_case, e.g. case_study)</span><input type="text" bind:value={creating.slug} required /></label>
			<label style="display:flex;align-items:center;gap:8px;">
				<input type="checkbox" bind:checked={creating.hasPublicRoutes} />
				<span>Has Public Routes</span>
			</label>
			{#if creating.hasPublicRoutes}
				<label><span>Route Prefix</span><input type="text" bind:value={creating.routePrefix} placeholder="case-studies" /></label>
			{/if}

			<div>
				<strong>Field Schema</strong>
				{#each creating.fields as field, idx (idx)}
					<div style="display:flex;gap:8px;margin-top:6px;flex-wrap:wrap;align-items:center;">
						<input type="text" aria-label={`Field ${idx + 1} name`} bind:value={field.name} placeholder="field_name" required />
						<input type="text" aria-label={`Field ${idx + 1} label`} bind:value={field.label} placeholder="Field Label" required />
						<select aria-label={`Field ${idx + 1} type`} bind:value={field.type}>
							{#each fieldTypes as ft (ft)}
								<option value={ft}>{ft}</option>
							{/each}
						</select>
						<label><input type="checkbox" bind:checked={field.required} /> Req</label>
						<label>
							<input
								type="checkbox"
								bind:checked={field.localized}
								onchange={() => {
									if (!field.localized) {
										field.searchable = false;
										field.sortable = false;
									}
								}}
							/> Loc
						</label>
						<label><input type="checkbox" bind:checked={field.searchable} disabled={!field.localized} /> Search</label>
						<label><input type="checkbox" bind:checked={field.sortable} disabled={!field.localized} /> Sort</label>
						{#if field.type === 'select' || field.type === 'multiselect'}
							<input
								type="text"
								aria-label={`Field ${idx + 1} options`}
								placeholder="opt1, opt2, opt3"
								bind:value={field.optionsText}
							/>
						{/if}
						<button type="button" aria-label={`Remove field ${idx + 1}`} class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => { if (creating) creating.fields = creating.fields.filter((_, i) => i !== idx); }}>×</button>
					</div>
				{/each}
				<button type="button" class="iikiti-btn iikiti-btn--small" style="margin-top:8px;" onclick={addField}>+ Add Field</button>
			</div>

			<div style="display:flex;gap:8px;">
				<button type="submit" class="iikiti-btn iikiti-btn--primary" disabled={saving}>{saving ? 'Saving…' : 'Save Content Type'}</button>
				<button type="button" class="iikiti-btn" onclick={() => (creating = null)}>Cancel</button>
			</div>
		</form>
	{/if}

	{#if loading}
		<p>Loading content types…</p>
	{:else if items.length === 0}
		<p>No custom content types defined yet.</p>
	{:else}
		<table class="iikiti-admin-table">
			<thead><tr><th>Label</th><th>Slug / Logical Type</th><th>Route Prefix</th><th>Fields</th><th>Actions</th></tr></thead>
			<tbody>
				{#each items as item (item.id)}
					<tr>
						<td><strong>{item.label}</strong></td>
						<td><code>{item.logicalType}</code></td>
						<td>{item.hasPublicRoutes ? `/${item.routePrefix || item.slug}` : '—'}</td>
						<td>{item.fields?.length ?? 0}</td>
						<td style="display:flex;gap:6px;">
							<a class="iikiti-btn iikiti-btn--small" href="#/content/entries/{item.slug}">Entries</a>
							<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => remove(item)}>Delete</button>
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{/if}
</div>
