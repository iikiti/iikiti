<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import PageHeader from '$components/PageHeader.svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import ExportToolbarButton from '../../shared/components/export/ExportToolbarButton.svelte';

	interface TaxonomyItem {
		id: number;
		label: string;
		slug: string;
		hierarchical: boolean;
		objectTypes: string[];
		isGlobal: boolean;
	}

	interface TermItem {
		id: number;
		taxonomyId: number;
		parentId: number | null;
		name: string;
		slug: string;
		path: string | null;
		position: number;
	}

	let { api }: { api: ApiClient } = $props();

	let taxonomies = $state<TaxonomyItem[]>([]);
	let selected = $state<TaxonomyItem | null>(null);
	let terms = $state<TermItem[]>([]);
	let loading = $state(true);
	let saving = $state(false);
	let error = $state('');
	let notice = $state('');
	let termsSeq = 0;

	let newTax = $state<{ label: string; slug: string; hierarchical: boolean } | null>(null);
	let newTerm = $state<{ name: string; slug: string; parentId: number | null } | null>(null);

	async function loadTaxonomies() {
		loading = true;
		error = '';
		try {
			const res = await api.get<{ items?: TaxonomyItem[] }>('/admin/taxonomies');
			taxonomies = Array.isArray(res?.items) ? res.items : [];
			if (selected) {
				const found = taxonomies.find((t) => t.id === selected?.id) ?? null;
				if (found) await selectTaxonomy(found);
				else {
					selected = null;
					terms = [];
				}
			}
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to load taxonomies';
		} finally {
			loading = false;
		}
	}

	async function selectTaxonomy(tax: TaxonomyItem) {
		const seq = ++termsSeq;
		selected = tax;
		newTerm = null;
		error = '';
		try {
			const res = await api.get<{ items?: TermItem[] }>(`/admin/taxonomies/${tax.id}/terms`);
			if (seq !== termsSeq) return;
			terms = Array.isArray(res?.items) ? res.items : [];
		} catch (err) {
			if (seq !== termsSeq) return;
			terms = [];
			error = err instanceof Error ? err.message : 'Failed to load terms';
		}
	}

	async function createTaxonomy(event: SubmitEvent) {
		event.preventDefault();
		if (!newTax || saving) return;
		saving = true;
		error = '';
		notice = '';
		try {
			await api.post('/admin/taxonomies', newTax);
			notice = 'Taxonomy created.';
			newTax = null;
			await loadTaxonomies();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to create taxonomy';
		} finally {
			saving = false;
		}
	}

	async function createTerm(event: SubmitEvent) {
		event.preventDefault();
		if (!selected || !newTerm || saving) return;
		saving = true;
		error = '';
		notice = '';
		try {
			await api.post(`/admin/taxonomies/${selected.id}/terms`, newTerm);
			notice = 'Term created.';
			newTerm = null;
			await selectTaxonomy(selected);
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to create term';
		} finally {
			saving = false;
		}
	}

	async function deleteTerm(term: TermItem) {
		if (!selected || !window.confirm(`Delete term "${term.name}"?`)) return;
		error = '';
		notice = '';
		try {
			await api.delete(`/admin/taxonomy-terms/${term.id}`);
			await selectTaxonomy(selected);
		} catch (err: any) {
			if (err?.status === 409) {
				if (!window.confirm(`${err.message}\n\nReparent child terms and delete anyway?`)) {
					return;
				}
				try {
					await api.delete(`/admin/taxonomy-terms/${term.id}?force=1`);
					await selectTaxonomy(selected);
				} catch (forceErr) {
					error = forceErr instanceof Error ? forceErr.message : 'Delete failed';
				}
				return;
			}
			error = err instanceof Error ? err.message : 'Delete failed';
		}
	}

	onMount(() => {
		void loadTaxonomies();
	});
</script>

<div class="iikiti-admin-page">
	<PageHeader title="Taxonomies" description="Manage hierarchical categories and flat tag vocabularies." />

	{#if error}
		<div class="iikiti-admin-banner iikiti-admin-banner--error" role="alert">{error}</div>
	{/if}
	{#if notice}
		<div class="iikiti-admin-banner iikiti-admin-banner--info" role="status">{notice}</div>
	{/if}

	<div style="margin-bottom:16px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
		<button type="button" class="iikiti-btn iikiti-btn--primary" onclick={() => (newTax = { label: '', slug: '', hierarchical: true })}>
			+ New Taxonomy
		</button>
		<ExportToolbarButton datasetKey="taxonomies" {api} label="Export Taxonomies" className="iikiti-btn" />
		<ExportToolbarButton datasetKey="taxonomy_terms" {api} label="Export Terms" className="iikiti-btn" />
	</div>

	{#if newTax}
		<form class="iikiti-admin-card" style="padding:16px;margin-bottom:16px;display:flex;flex-direction:column;gap:10px;" onsubmit={createTaxonomy}>
			<h2>New Taxonomy</h2>
			<label><span>Label</span><input type="text" bind:value={newTax.label} required /></label>
			<label><span>Slug</span><input type="text" bind:value={newTax.slug} placeholder="categories" /></label>
			<label style="display:flex;align-items:center;gap:8px;">
				<input type="checkbox" bind:checked={newTax.hierarchical} />
				<span>Hierarchical (categories with parent/child nesting)</span>
			</label>
			<div style="display:flex;gap:8px;">
				<button type="submit" class="iikiti-btn iikiti-btn--primary" disabled={saving}>{saving ? 'Creating…' : 'Create'}</button>
				<button type="button" class="iikiti-btn" onclick={() => (newTax = null)}>Cancel</button>
			</div>
		</form>
	{/if}

	{#if loading}
		<p>Loading taxonomies…</p>
	{:else}
		<div style="display:grid;grid-template-columns:1fr 2fr;gap:20px;align-items:start;">
			<div class="iikiti-admin-card" style="padding:12px;">
				<h2>Vocabularies</h2>
				{#if taxonomies.length === 0}
					<p>No taxonomies yet.</p>
				{:else}
					<ul style="list-style:none;padding:0;margin:0;display:flex;flex-direction:column;gap:6px;">
						{#each taxonomies as tax (tax.id)}
							<li>
								<button
									type="button"
									class="iikiti-btn"
									aria-pressed={selected?.id === tax.id}
									style="width:100%;text-align:left;{selected?.id === tax.id ? 'font-weight:700;' : ''}"
									onclick={() => selectTaxonomy(tax)}
								>
									{tax.label} <small>({tax.hierarchical ? 'Hierarchical' : 'Flat'})</small>
								</button>
							</li>
						{/each}
					</ul>
				{/if}
			</div>

			<div class="iikiti-admin-card" style="padding:12px;">
				{#if !selected}
					<p>Select a taxonomy to view and manage its terms.</p>
				{:else}
					<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
						<h2>{selected.label} Terms</h2>
						<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--primary" onclick={() => (newTerm = { name: '', slug: '', parentId: null })}>
							+ Add Term
						</button>
					</div>

					{#if newTerm}
						<form style="display:flex;flex-direction:column;gap:8px;margin-bottom:12px;" onsubmit={createTerm}>
							<label><span>Name</span><input type="text" bind:value={newTerm.name} required /></label>
							<label><span>Slug (optional)</span><input type="text" bind:value={newTerm.slug} /></label>
							{#if selected.hierarchical}
								<label>
									<span>Parent Term</span>
									<select bind:value={newTerm.parentId}>
										<option value={null}>— Root —</option>
										{#each terms as t (t.id)}
											<option value={t.id}>{t.path || t.name}</option>
										{/each}
									</select>
								</label>
							{/if}
							<div style="display:flex;gap:8px;">
								<button type="submit" class="iikiti-btn iikiti-btn--small iikiti-btn--primary" disabled={saving}>{saving ? 'Saving…' : 'Save Term'}</button>
								<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => (newTerm = null)}>Cancel</button>
							</div>
						</form>
					{/if}

					{#if terms.length === 0}
						<p>No terms yet.</p>
					{:else}
						{#snippet pathCell(term: TermItem)}
							<code>{term.path || term.slug}</code>
						{/snippet}

						{#snippet actionsCell(term: TermItem)}
							<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => deleteTerm(term)}>Delete</button>
						{/snippet}

						{@const termColumns: DataTableColumn<TermItem>[] = [
							{ key: 'name', label: 'Name' },
							{
								key: 'path',
								label: 'Path',
								sortValue: (row) => row.path || row.slug,
								cell: pathCell,
							},
							{ key: 'actions', label: 'Actions', sortable: false, cell: actionsCell },
						]}

						<DataTable
							data={terms}
							columns={termColumns}
							rowKey={(row) => row.id}
							emptyMessage="No terms yet."
						/>
					{/if}
				{/if}
			</div>
		</div>
	{/if}
</div>
