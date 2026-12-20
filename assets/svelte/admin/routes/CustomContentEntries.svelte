<script lang="ts">
	import type { ApiClient } from '$lib/api';
	import type { AdminScreen } from '$types';
	import PageHeader from '$components/PageHeader.svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';
	import BulkContentActionBar from '../components/BulkContentActionBar.svelte';
	import ExportToolbarButton from '../../shared/components/export/ExportToolbarButton.svelte';
	import RichTextEditor from '../../shared/RichTextEditor.svelte';
	import ImpactGraphModal from '$components/ImpactGraphModal.svelte';

	interface EntryItem {
		id: number;
		title: string;
		slug: string | null;
		path: string | null;
		isPublished: boolean;
		publishState: string;
		values: Record<string, unknown>;
		editorUrl: string | null;
	}

	let { api, screen = null }: { api: ApiClient; screen?: AdminScreen | null } = $props();

	const typeSlug = $derived(String(screen?.config?.typeSlug ?? ''));
	let contentType = $state<{ label: string; pluralLabel: string; isPublishable?: boolean; fields: Array<Record<string, any>> } | null>(null);
	let showDeprecated = $state(false);
	let items = $state<EntryItem[]>([]);
	let loading = $state(false);
	let saving = $state(false);
	let error = $state('');
	let notice = $state('');
	let editing = $state<{ id?: number; title: string; slug: string; values: Record<string, unknown> } | null>(null);
	let jsonDrafts = $state<Record<string, string>>({});
	let selectedIds = $state<number[]>([]);
	let loadSeq = 0;

	const selectedBulkItems = $derived(
		items
			.filter((e) => selectedIds.includes(e.id))
			.map((e) => ({ objectType: 'customcontententry' as const, objectId: e.id, title: e.title })),
	);
	const allSelected = $derived(items.length > 0 && items.every((e) => selectedIds.includes(e.id)));

	function toggleSelectAll() {
		selectedIds = allSelected ? [] : items.map((e) => e.id);
	}

	function toggleSelect(id: number) {
		selectedIds = selectedIds.includes(id) ? selectedIds.filter((x) => x !== id) : [...selectedIds, id];
	}

	function isPlainObject(val: unknown): val is Record<string, unknown> {
		return Boolean(val && typeof val === 'object' && !Array.isArray(val));
	}

	function readLocalizedOrScalar(val: unknown): string {
		if (val === null || val === undefined) return '';
		if (isPlainObject(val)) {
			const keys = Object.keys(val);
			if (keys.length === 0) return '';
			const first = val[keys[0]];
			return typeof first === 'string' || typeof first === 'number' ? String(first) : JSON.stringify(val);
		}
		return String(val);
	}

	function writeLocalizedOrScalar(field: Record<string, any>, nextVal: string) {
		if (!editing) return;
		const prev = editing.values[field.name];
		if (field.localized && isPlainObject(prev)) {
			const keys = Object.keys(prev);
			const localeKey = keys[0] ?? 'en';
			editing.values[field.name] = { ...prev, [localeKey]: nextVal };
		} else {
			editing.values[field.name] = nextVal;
		}
	}

	function formatIdList(val: unknown): string {
		if (Array.isArray(val)) return val.join(', ');
		if (typeof val === 'number' || typeof val === 'string') return String(val);
		return '';
	}

	function parseIdList(raw: string): number[] | number | null {
		const parts = raw
			.split(',')
			.map((s) => s.trim())
			.filter(Boolean)
			.map((s) => Number(s))
			.filter((n) => Number.isInteger(n) && n > 0);
		if (parts.length === 0) return null;
		return parts.length === 1 ? parts[0] : parts;
	}

	async function load() {
		if (!typeSlug) {
			loading = false;
			return;
		}
		const seq = ++loadSeq;
		loading = true;
		error = '';
		try {
			const res = await api.get<{ contentType?: any; items?: EntryItem[] }>(`/admin/content-entries/${encodeURIComponent(typeSlug)}`);
			if (seq !== loadSeq) return;
			contentType = res?.contentType ?? null;
			items = Array.isArray(res?.items) ? res.items : [];
		} catch (err) {
			if (seq !== loadSeq) return;
			error = err instanceof Error ? err.message : 'Failed to load entries';
		} finally {
			if (seq === loadSeq) {
				loading = false;
			}
		}
	}

	function startNew() {
		jsonDrafts = {};
		editing = { title: '', slug: '', values: {} };
	}

	function startEdit(item: EntryItem) {
		const snapValues = $state.snapshot(item.values);
		const values = snapValues && typeof snapValues === 'object' ? structuredClone(snapValues) : {};
		const drafts: Record<string, string> = {};
		for (const field of contentType?.fields ?? []) {
			if (field.deprecated) continue;
			if (field.type === 'json') {
				drafts[field.name] = values[field.name] !== undefined && values[field.name] !== null
					? JSON.stringify(values[field.name], null, 2)
					: '';
			}
		}
		jsonDrafts = drafts;
		editing = {
			id: item.id,
			title: item.title ?? '',
			slug: item.slug ?? '',
			values,
		};
	}

	async function saveEntry(event: SubmitEvent) {
		event.preventDefault();
		if (!editing || !typeSlug || saving) return;
		error = '';
		notice = '';
		const payloadValues: Record<string, unknown> = { ...editing.values };
		for (const field of contentType?.fields ?? []) {
			if (field.deprecated) continue;
			if (field.type === 'json') {
				const raw = (jsonDrafts[field.name] ?? '').trim();
				if (raw === '') {
					payloadValues[field.name] = null;
				} else {
					try {
						payloadValues[field.name] = JSON.parse(raw);
					} catch {
						error = `Field "${field.label || field.name}" must contain valid JSON.`;
						return;
					}
				}
			}
		}
		saving = true;
		try {
			if (editing.id) {
				await api.put(`/admin/content-entries/${encodeURIComponent(typeSlug)}/${editing.id}`, {
					title: editing.title,
					values: payloadValues,
				});
				notice = 'Entry updated.';
			} else {
				await api.post(`/admin/content-entries/${encodeURIComponent(typeSlug)}`, {
					...editing,
					values: payloadValues,
				});
				notice = 'Entry created.';
			}
			editing = null;
			jsonDrafts = {};
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to save entry';
		} finally {
			saving = false;
		}
	}

	async function publishEntry(item: EntryItem) {
		if (!typeSlug) return;
		error = '';
		notice = '';
		try {
			await api.post(`/admin/content-entries/${encodeURIComponent(typeSlug)}/${item.id}/publish`, {});
			notice = `Published "${item.title}".`;
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to publish entry';
		}
	}

	let deletingEntry = $state<EntryItem | null>(null);

	function deleteEntry(item: EntryItem) {
		deletingEntry = item;
	}

	async function confirmDeleteEntry(opts: { force: boolean }) {
		const item = deletingEntry;
		if (!item || !typeSlug) return;
		error = '';
		notice = '';
		const suffix = opts.force ? '?force=1' : '';
		await api.delete(`/admin/content-entries/${encodeURIComponent(typeSlug)}/${item.id}${suffix}`);
		notice = 'Entry deleted.';
		deletingEntry = null;
		await load();
	}

	$effect(() => {
		const slug = typeSlug;
		editing = null;
		selectedIds = [];
		error = '';
		notice = '';
		if (slug) {
			void load();
		} else {
			items = [];
			loading = false;
		}
	});
</script>

<div class="iikiti-admin-page">
	<PageHeader title={contentType?.pluralLabel ?? screen?.title ?? 'Entries'} description={screen?.description} />

	{#if error}
		<div class="iikiti-admin-banner iikiti-admin-banner--error" role="alert">{error}</div>
	{/if}
	{#if notice}
		<div class="iikiti-admin-banner iikiti-admin-banner--info" role="status">{notice}</div>
	{/if}

	<div style="margin-bottom:16px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
		<button type="button" class="iikiti-btn iikiti-btn--primary" onclick={startNew}>
			+ New {contentType?.label ?? 'Entry'}
		</button>
		{#if typeSlug}
			<ExportToolbarButton datasetKey={`custom_content:${typeSlug}`} {selectedIds} {api} label="Export" className="iikiti-btn" />
		{/if}
	</div>

	{#if editing}
		<form class="iikiti-admin-card" style="padding:16px;margin-bottom:16px;display:flex;flex-direction:column;gap:10px;" onsubmit={saveEntry}>
			<h2>{editing.id ? `Edit ${contentType?.label ?? 'Entry'} #${editing.id}` : `New ${contentType?.label ?? 'Entry'}`}</h2>
			<label><span>Title</span><input type="text" bind:value={editing.title} required /></label>
			{#if !editing.id}
				<label><span>Slug (optional)</span><input type="text" bind:value={editing.slug} /></label>
			{/if}
			{#if (contentType?.fields ?? []).some((f) => Boolean(f.deprecated))}
				<label style="display:flex;align-items:center;gap:6px;font-size:0.9em;opacity:0.85;">
					<input type="checkbox" bind:checked={showDeprecated} />
					<span>Show deprecated fields (read-only)</span>
				</label>
			{/if}
			{#each (contentType?.fields ?? []).filter((f) => !f.deprecated || showDeprecated) as field (field.name)}
				<div style="display:flex;flex-direction:column;gap:4px;{field.deprecated ? 'opacity:0.65;' : ''}">
					<label id="cce-{field.name}-label" for="cce-{field.name}">
						{field.label || field.name}{field.required ? ' *' : ''}{field.deprecated ? ' (Deprecated — read-only)' : ''}
					</label>
					{#if field.deprecated}
						<input id="cce-{field.name}" type="text" value={editing.values[field.name] !== null && typeof editing.values[field.name] === 'object' ? JSON.stringify(editing.values[field.name]) : String(editing.values[field.name] ?? '')} disabled readonly />
					{:else if field.type === 'boolean'}
						<input id="cce-{field.name}" type="checkbox" checked={Boolean(editing.values[field.name])} onchange={(e) => { if (editing) editing.values[field.name] = (e.currentTarget as HTMLInputElement).checked; }} />
					{:else if field.type === 'richtext'}
						<RichTextEditor
							id="cce-{field.name}"
							ariaLabelledBy="cce-{field.name}-label"
							value={readLocalizedOrScalar(editing.values[field.name])}
							onchange={(html: string) => writeLocalizedOrScalar(field, html)}
						/>
					{:else if field.type === 'textarea'}
						<textarea id="cce-{field.name}" rows="3" required={Boolean(field.required)} value={readLocalizedOrScalar(editing.values[field.name])} oninput={(e) => writeLocalizedOrScalar(field, (e.currentTarget as HTMLTextAreaElement).value)}></textarea>
					{:else if field.type === 'json'}
						<textarea
							id="cce-{field.name}"
							rows="4"
							style="font-family:monospace;"
							placeholder={'{"key":"value"}'}
							value={jsonDrafts[field.name] ?? ''}
							oninput={(e) => { jsonDrafts[field.name] = (e.currentTarget as HTMLTextAreaElement).value; }}
						></textarea>
					{:else if field.type === 'multiselect'}
						{@const selectedList = Array.isArray(editing.values[field.name]) ? (editing.values[field.name] as unknown[]).map(String) : []}
						<div id="cce-{field.name}" style="display:flex;gap:10px;flex-wrap:wrap;">
							{#each field.options ?? [] as opt}
								{@const optStr = String(opt)}
								<label style="display:flex;align-items:center;gap:4px;">
									<input
										type="checkbox"
										checked={selectedList.includes(optStr)}
										onchange={(e) => {
											if (!editing) return;
											const checked = (e.currentTarget as HTMLInputElement).checked;
											const next = checked
												? [...new Set([...selectedList, optStr])]
												: selectedList.filter((v) => v !== optStr);
											editing.values[field.name] = next;
										}}
									/>
									<span>{optStr}</span>
								</label>
							{/each}
						</div>
					{:else if field.type === 'media' || field.type === 'relation' || field.type === 'taxonomy'}
						<input
							id="cce-{field.name}"
							type="text"
							placeholder="Comma-separated IDs (e.g. 12, 15)"
							value={formatIdList(editing.values[field.name])}
							oninput={(e) => { if (editing) editing.values[field.name] = parseIdList((e.currentTarget as HTMLInputElement).value); }}
						/>
					{:else if field.type === 'select'}
						<select id="cce-{field.name}" required={Boolean(field.required)} value={String(editing.values[field.name] ?? '')} onchange={(e) => { if (editing) editing.values[field.name] = (e.currentTarget as HTMLSelectElement).value; }}>
							<option value="">— Select —</option>
							{#each field.options ?? [] as opt}
								<option value={String(opt)}>{String(opt)}</option>
							{/each}
						</select>
					{:else if field.type === 'number'}
						<input
							id="cce-{field.name}"
							type="number"
							step="any"
							required={Boolean(field.required)}
							value={editing.values[field.name] ?? ''}
							oninput={(e) => {
								if (!editing) return;
								const raw = (e.currentTarget as HTMLInputElement).value;
								editing.values[field.name] = raw === '' ? null : Number(raw);
							}}
						/>
					{:else}
						<input
							id="cce-{field.name}"
							type={field.type === 'email' ? 'email' : field.type === 'url' ? 'url' : field.type === 'date' ? 'date' : field.type === 'datetime' ? 'datetime-local' : 'text'}
							required={Boolean(field.required)}
							value={readLocalizedOrScalar(editing.values[field.name])}
							oninput={(e) => writeLocalizedOrScalar(field, (e.currentTarget as HTMLInputElement).value)}
						/>
					{/if}
				</div>
			{/each}
			<div style="display:flex;gap:8px;">
				<button type="submit" class="iikiti-btn iikiti-btn--primary" disabled={saving}>{saving ? 'Saving…' : (editing.id ? 'Save' : 'Create')}</button>
				<button type="button" class="iikiti-btn" onclick={() => (editing = null)}>Cancel</button>
			</div>
		</form>
	{/if}

	{#if loading}
		<p>Loading entries…</p>
	{:else if items.length === 0}
		<p>No entries yet.</p>
	{:else}
		{#snippet selectAllHeader()}
			<input type="checkbox" checked={allSelected} onchange={toggleSelectAll} aria-label="Select all entries" />
		{/snippet}

		{#snippet selectCell(item: EntryItem)}
			<input type="checkbox" checked={selectedIds.includes(item.id)} onchange={() => toggleSelect(item.id)} aria-label={`Select ${item.title || item.id}`} />
		{/snippet}

		{#snippet titleCell(item: EntryItem)}
			<strong>{item.title}</strong>
		{/snippet}

		{#snippet pathCell(item: EntryItem)}
			<code>{item.path ? `/${item.path}` : '—'}</code>
		{/snippet}

		{#snippet actionsCell(item: EntryItem)}
			<div style="display:flex;gap:6px;flex-wrap:wrap;">
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => startEdit(item)}>Edit</button>
				{#if contentType?.isPublishable !== false && !item.isPublished}
					<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => publishEntry(item)}>Publish</button>
				{/if}
				{#if item.editorUrl}
					<a class="iikiti-btn iikiti-btn--small" href={item.editorUrl} target="_blank" rel="noopener noreferrer">Edit Blocks</a>
				{/if}
				<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => deleteEntry(item)}>Delete</button>
			</div>
		{/snippet}

		{@const columns: DataTableColumn<EntryItem>[] = [
			{ key: 'select', label: '', sortable: false, headerClass: 'w-8', header: selectAllHeader, cell: selectCell },
			{ key: 'title', label: 'Title', cell: titleCell },
			{ key: 'path', label: 'Path', sortValue: (row) => row.path ?? '', cell: pathCell },
			{
				key: 'publishState',
				label: 'Status',
				sortValue: (row) => (row.isPublished ? 'Published' : row.publishState || 'Draft'),
				render: (_v, row) => (row.isPublished ? 'Published' : row.publishState || 'Draft'),
			},
			{ key: 'actions', label: 'Actions', sortable: false, cell: actionsCell },
		]}

		<DataTable
			data={items}
			{columns}
			rowKey={(row) => row.id}
			emptyMessage="No entries yet."
		/>
		<BulkContentActionBar
			{api}
			selectedItems={selectedBulkItems}
			onClear={() => (selectedIds = [])}
			onCompleted={() => { selectedIds = []; void load(); }}
		/>
	{/if}

	<ImpactGraphModal
		open={deletingEntry !== null}
		targetType="custom_content_entry"
		targetId={deletingEntry?.id ?? ''}
		targetLabel={deletingEntry?.title ?? ''}
		action="delete"
		apiClient={api}
		onConfirm={confirmDeleteEntry}
		onClose={() => (deletingEntry = null)}
	/>
</div>
