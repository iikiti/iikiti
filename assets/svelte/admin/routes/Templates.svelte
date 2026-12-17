<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import PageHeader from '$components/PageHeader.svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import RuleBuilder, { type RuleItem } from '../../shared/RuleBuilder.svelte';

	interface TemplateItem {
		id?: number;
		title: string;
		layout: string;
		regions: Array<{ id: string; name: string; role: string }>;
		assignments: RuleItem[];
	}

	let { api }: { api: ApiClient } = $props();

	let items = $state<TemplateItem[]>([]);
	let layouts = $state<Array<{ id: string; label: string }>>([{ id: 'default', label: 'Default' }]);
	let availableRules = $state<Array<{ name: string; label: string }>>([]);
	let loading = $state(true);
	let saving = $state(false);
	let rulesValid = $state(true);
	let error = $state('');
	let notice = $state('');
	let editing = $state<TemplateItem | null>(null);

	async function load() {
		loading = true;
		error = '';
		try {
			const [listRes, metaRes] = await Promise.all([
				api.get<any>('/admin/templates'),
				api.get<any>('/admin/templates/meta'),
			]);
			const members = listRes?.['hydra:member'] ?? listRes?.member ?? listRes?.items ?? [];
			items = Array.isArray(members) ? members : [];
			if (Array.isArray(metaRes?.layouts)) layouts = metaRes.layouts;
			if (Array.isArray(metaRes?.rules)) availableRules = metaRes.rules;
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to load templates';
		} finally {
			loading = false;
		}
	}

	function startNew() {
		rulesValid = true;
		editing = {
			title: '',
			layout: layouts[0]?.id ?? 'default',
			regions: [{ id: 'main', name: 'Main Content', role: 'main' }],
			assignments: [],
		};
	}

	function startEdit(item: TemplateItem) {
		rulesValid = true;
		const snapRegions = $state.snapshot(item.regions);
		const snapAssignments = $state.snapshot(item.assignments);
		editing = {
			id: item.id,
			title: item.title ?? '',
			layout: item.layout ?? 'default',
			regions: Array.isArray(snapRegions) && snapRegions.length > 0 ? structuredClone(snapRegions) : [{ id: 'main', name: 'Main Content', role: 'main' }],
			assignments: Array.isArray(snapAssignments) ? structuredClone(snapAssignments) : [],
		};
	}

	async function save(event: SubmitEvent) {
		event.preventDefault();
		if (!editing || saving || !rulesValid) return;
		saving = true;
		error = '';
		notice = '';
		try {
			if (editing.id) {
				await api.put(`/admin/templates/${editing.id}`, editing);
				notice = 'Template updated.';
			} else {
				await api.post('/admin/templates', editing);
				notice = 'Template created.';
			}
			editing = null;
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to save template';
		} finally {
			saving = false;
		}
	}

	async function cloneTemplate(item: TemplateItem) {
		if (!item.id) return;
		error = '';
		notice = '';
		try {
			await api.post(`/admin/templates/${item.id}/clone`, {});
			notice = `Cloned "${item.title}".`;
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Clone failed';
		}
	}

	async function deleteTemplate(item: TemplateItem) {
		if (!item.id) return;
		if (!window.confirm(`Delete template "${item.title}"?`)) return;
		error = '';
		notice = '';
		try {
			await api.delete(`/admin/templates/${item.id}`);
			notice = 'Template deleted.';
			await load();
		} catch (err: any) {
			if (err?.status === 409) {
				if (!window.confirm(`${err.message}\n\nDetach assigned pages and delete anyway?`)) {
					return;
				}
				try {
					await api.delete(`/admin/templates/${item.id}?force=1`);
					notice = 'Template detached and deleted.';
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
	<PageHeader title="Templates" description="Manage page templates, Twig layouts, regions, and assignment rules." />

	{#if error}
		<div class="iikiti-admin-banner iikiti-admin-banner--error" role="alert">{error}</div>
	{/if}
	{#if notice}
		<div class="iikiti-admin-banner iikiti-admin-banner--info" role="status">{notice}</div>
	{/if}

	<div style="margin-bottom:16px;">
		<button type="button" class="iikiti-btn iikiti-btn--primary" onclick={startNew}>+ New Template</button>
	</div>

	{#if editing}
		<form class="iikiti-admin-card" style="padding:16px;margin-bottom:20px;display:flex;flex-direction:column;gap:12px;" onsubmit={save}>
			<h2>{editing.id ? `Edit Template #${editing.id}` : 'New Template'}</h2>

			<label>
				<span>Title</span>
				<input type="text" bind:value={editing.title} required />
			</label>

			<label>
				<span>Layout</span>
				<select bind:value={editing.layout}>
					{#each layouts as l (l.id)}
						<option value={l.id}>{l.label}</option>
					{/each}
				</select>
			</label>

			<div>
				<strong>Assignment Rules</strong>
				{#key editing.id ?? 'new'}
					<RuleBuilder
						rules={editing.assignments}
						{availableRules}
						onchange={(next) => { if (editing) editing.assignments = next; }}
						onvaliditychange={(valid) => (rulesValid = valid)}
					/>
				{/key}
			</div>

			<div style="display:flex;gap:8px;">
				<button type="submit" class="iikiti-btn iikiti-btn--primary" disabled={saving || !rulesValid}>{saving ? 'Saving…' : 'Save Template'}</button>
				<button type="button" class="iikiti-btn" onclick={() => (editing = null)}>Cancel</button>
			</div>
		</form>
	{/if}

	{#if loading}
		<p>Loading templates…</p>
	{:else if items.length === 0}
		<p>No templates found.</p>
	{:else}
		{#snippet titleCell(item: TemplateItem)}
			<strong>{item.title || '(Untitled)'}</strong>
		{/snippet}

		{#snippet actionsCell(item: TemplateItem)}
			<div style="display:flex;gap:6px;flex-wrap:wrap;">
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => startEdit(item)}>Edit</button>
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => cloneTemplate(item)}>Clone</button>
				<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => deleteTemplate(item)}>Delete</button>
			</div>
		{/snippet}

		{@const columns: DataTableColumn<TemplateItem>[] = [
			{ key: 'id', label: 'ID' },
			{ key: 'title', label: 'Title', cell: titleCell },
			{ key: 'layout', label: 'Layout' },
			{
				key: 'regions',
				label: 'Regions',
				sortValue: (row) => row.regions?.length ?? 0,
				render: (_v, row) => String(row.regions?.length ?? 0),
			},
			{
				key: 'assignments',
				label: 'Rules',
				sortValue: (row) => row.assignments?.length ?? 0,
				render: (_v, row) => String(row.assignments?.length ?? 0),
			},
			{ key: 'actions', label: 'Actions', sortable: false, cell: actionsCell },
		]}

		<DataTable
			data={items}
			{columns}
			rowKey={(row, idx) => row.id ?? idx}
			emptyMessage="No templates found."
		/>
	{/if}
</div>
