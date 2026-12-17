<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import PageHeader from '$components/PageHeader.svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import RuleBuilder, { type RuleItem } from '../../shared/RuleBuilder.svelte';

	interface ShellItem {
		id?: number;
		name: string;
		role: string;
		priority: number;
		enabled: boolean;
		displayRules: RuleItem[];
		blocks: unknown[];
	}

	let { api }: { api: ApiClient } = $props();

	let items = $state<ShellItem[]>([]);
	let roleFilter = $state('');
	let loading = $state(true);
	let saving = $state(false);
	let rulesValid = $state(true);
	let error = $state('');
	let notice = $state('');
	let editing = $state<ShellItem | null>(null);
	let availableRules = $state<{ name: string; label: string }[] | undefined>(undefined);

	const filtered = $derived(roleFilter ? items.filter((s) => s.role === roleFilter) : items);

	async function loadMeta() {
		try {
			const meta = await api.get<{ rules?: { name: string; label?: string }[] }>('/admin/templates/meta');
			if (Array.isArray(meta?.rules) && meta.rules.length > 0) {
				availableRules = meta.rules.map((r) => ({ name: r.name, label: r.label ?? r.name }));
			}
		} catch {
			// Keep RuleBuilder defaults when metadata endpoint is unavailable.
		}
	}

	async function load() {
		loading = true;
		error = '';
		try {
			const res = await api.get<any>('/admin/shells');
			const members = res?.['hydra:member'] ?? res?.member ?? (Array.isArray(res) ? res : []);
			items = Array.isArray(members) ? members : [];
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to load layouts';
		} finally {
			loading = false;
		}
	}

	function startNew() {
		rulesValid = true;
		editing = { name: '', role: 'header', priority: 0, enabled: true, displayRules: [], blocks: [] };
	}

	function startEdit(item: ShellItem) {
		rulesValid = true;
		const snapRules = $state.snapshot(item.displayRules);
		const snapBlocks = $state.snapshot(item.blocks);
		editing = {
			id: item.id,
			name: item.name ?? '',
			role: item.role ?? 'header',
			priority: Number(item.priority ?? 0),
			enabled: Boolean(item.enabled ?? true),
			displayRules: Array.isArray(snapRules) ? structuredClone(snapRules) : [],
			blocks: Array.isArray(snapBlocks) ? structuredClone(snapBlocks) : [],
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
				await api.put(`/admin/shells/${editing.id}`, editing);
				notice = 'Layout updated.';
			} else {
				await api.post('/admin/shells', editing);
				notice = 'Layout created.';
			}
			editing = null;
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to save layout';
		} finally {
			saving = false;
		}
	}

	async function toggleEnabled(item: ShellItem) {
		if (!item.id) return;
		error = '';
		notice = '';
		try {
			await api.put(`/admin/shells/${item.id}`, { ...$state.snapshot(item), enabled: !item.enabled });
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to update layout';
		}
	}

	async function remove(item: ShellItem) {
		if (!item.id || !window.confirm(`Delete layout "${item.name}"?`)) return;
		error = '';
		notice = '';
		try {
			await api.delete(`/admin/shells/${item.id}`);
			notice = 'Layout deleted.';
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to delete layout';
		}
	}

	onMount(() => {
		void load();
		void loadMeta();
	});
</script>

<div class="iikiti-admin-page">
	<PageHeader title="Layouts & Shells" description="Manage global headers, footers, sidebars, and dialogs." />

	{#if error}
		<div class="iikiti-admin-banner iikiti-admin-banner--error" role="alert">{error}</div>
	{/if}
	{#if notice}
		<div class="iikiti-admin-banner iikiti-admin-banner--info" role="status">{notice}</div>
	{/if}

	<div style="display:flex;gap:12px;margin-bottom:16px;flex-wrap:wrap;">
		<button type="button" class="iikiti-btn iikiti-btn--primary" onclick={startNew}>+ New Layout</button>
		<select aria-label="Filter by role" bind:value={roleFilter}>
			<option value="">All roles</option>
			<option value="header">Header</option>
			<option value="footer">Footer</option>
			<option value="aside">Sidebar</option>
			<option value="dialog">Dialog</option>
		</select>
	</div>

	{#if editing}
		<form class="iikiti-admin-card" style="padding:16px;margin-bottom:20px;display:flex;flex-direction:column;gap:12px;" onsubmit={save}>
			<h2>{editing.id ? `Edit Layout #${editing.id}` : 'New Layout'}</h2>

			<label>
				<span>Name</span>
				<input type="text" bind:value={editing.name} required />
			</label>

			<label>
				<span>Role</span>
				<select bind:value={editing.role}>
					<option value="header">Header</option>
					<option value="footer">Footer</option>
					<option value="aside">Sidebar</option>
					<option value="dialog">Dialog</option>
				</select>
			</label>

			<label>
				<span>Priority</span>
				<input type="number" bind:value={editing.priority} />
			</label>

			<label style="display:flex;align-items:center;gap:8px;">
				<input type="checkbox" bind:checked={editing.enabled} />
				<span>Enabled</span>
			</label>

			<div>
				<strong>Display Rules</strong>
				{#key editing.id ?? 'new'}
					<RuleBuilder
						rules={editing.displayRules}
						{availableRules}
						showPriority={false}
						onchange={(next) => { if (editing) editing.displayRules = next; }}
						onvaliditychange={(valid) => (rulesValid = valid)}
					/>
				{/key}
			</div>

			<div style="display:flex;gap:8px;">
				<button type="submit" class="iikiti-btn iikiti-btn--primary" disabled={saving || !rulesValid}>{saving ? 'Saving…' : 'Save Layout'}</button>
				<button type="button" class="iikiti-btn" onclick={() => (editing = null)}>Cancel</button>
			</div>
		</form>
	{/if}

	{#if loading}
		<p>Loading layouts…</p>
	{:else if filtered.length === 0}
		<p>No layouts found.</p>
	{:else}
		{#snippet nameCell(item: ShellItem)}
			<strong>{item.name}</strong>
		{/snippet}

		{#snippet actionsCell(item: ShellItem)}
			<div style="display:flex;gap:6px;flex-wrap:wrap;">
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => startEdit(item)}>Edit</button>
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => toggleEnabled(item)}>
					{item.enabled ? 'Disable' : 'Enable'}
				</button>
				<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => remove(item)}>Delete</button>
			</div>
		{/snippet}

		{@const columns: DataTableColumn<ShellItem>[] = [
			{ key: 'id', label: 'ID' },
			{ key: 'name', label: 'Name', cell: nameCell },
			{ key: 'role', label: 'Role' },
			{ key: 'priority', label: 'Priority' },
			{ key: 'enabled', label: 'Enabled', render: (v) => (v ? 'Yes' : 'No') },
			{ key: 'actions', label: 'Actions', sortable: false, cell: actionsCell },
		]}

		<DataTable
			data={filtered}
			{columns}
			rowKey={(row, idx) => row.id ?? idx}
			emptyMessage="No layouts found."
		/>
	{/if}
</div>
