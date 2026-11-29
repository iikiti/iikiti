<script lang="ts">
	import type { ApiClient } from '$lib/api';
	import type { AdminScreen } from '$types';
	import PageHeader from '$components/PageHeader.svelte';
	import RichTextEditor from '../../shared/RichTextEditor.svelte';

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
	let items = $state<EntryItem[]>([]);
	let loading = $state(false);
	let saving = $state(false);
	let error = $state('');
	let notice = $state('');
	let editing = $state<{ id?: number; title: string; slug: string; values: Record<string, unknown> } | null>(null);
	let loadSeq = 0;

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
		editing = { title: '', slug: '', values: {} };
	}

	function startEdit(item: EntryItem) {
		const snapValues = $state.snapshot(item.values);
		editing = {
			id: item.id,
			title: item.title ?? '',
			slug: item.slug ?? '',
			values: snapValues && typeof snapValues === 'object' ? structuredClone(snapValues) : {},
		};
	}

	async function saveEntry(event: SubmitEvent) {
		event.preventDefault();
		if (!editing || !typeSlug || saving) return;
		saving = true;
		error = '';
		notice = '';
		try {
			if (editing.id) {
				await api.put(`/admin/content-entries/${encodeURIComponent(typeSlug)}/${editing.id}`, {
					title: editing.title,
					values: editing.values,
				});
				notice = 'Entry updated.';
			} else {
				await api.post(`/admin/content-entries/${encodeURIComponent(typeSlug)}`, editing);
				notice = 'Entry created.';
			}
			editing = null;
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

	async function deleteEntry(item: EntryItem) {
		if (!typeSlug || !window.confirm(`Delete "${item.title}"?`)) return;
		error = '';
		notice = '';
		try {
			await api.delete(`/admin/content-entries/${encodeURIComponent(typeSlug)}/${item.id}`);
			notice = 'Entry deleted.';
			await load();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to delete entry';
		}
	}

	$effect(() => {
		const slug = typeSlug;
		editing = null;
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

	<div style="margin-bottom:16px;">
		<button type="button" class="iikiti-btn iikiti-btn--primary" onclick={startNew}>
			+ New {contentType?.label ?? 'Entry'}
		</button>
	</div>

	{#if editing}
		<form class="iikiti-admin-card" style="padding:16px;margin-bottom:16px;display:flex;flex-direction:column;gap:10px;" onsubmit={saveEntry}>
			<h2>{editing.id ? `Edit ${contentType?.label ?? 'Entry'} #${editing.id}` : `New ${contentType?.label ?? 'Entry'}`}</h2>
			<label><span>Title</span><input type="text" bind:value={editing.title} required /></label>
			{#if !editing.id}
				<label><span>Slug (optional)</span><input type="text" bind:value={editing.slug} /></label>
			{/if}
			{#each contentType?.fields ?? [] as field (field.name)}
				<div style="display:flex;flex-direction:column;gap:4px;">
					<label id="cce-{field.name}-label" for="cce-{field.name}">{field.label || field.name}{field.required ? ' *' : ''}</label>
					{#if field.type === 'boolean'}
						<input id="cce-{field.name}" type="checkbox" checked={Boolean(editing.values[field.name])} onchange={(e) => { if (editing) editing.values[field.name] = (e.currentTarget as HTMLInputElement).checked; }} />
					{:else if field.type === 'richtext'}
						<RichTextEditor
							id="cce-{field.name}"
							ariaLabelledBy="cce-{field.name}-label"
							value={String(editing.values[field.name] ?? '')}
							onchange={(html: string) => { if (editing) editing.values[field.name] = html; }}
						/>
					{:else if field.type === 'textarea'}
						<textarea id="cce-{field.name}" rows="3" required={Boolean(field.required)} value={String(editing.values[field.name] ?? '')} oninput={(e) => { if (editing) editing.values[field.name] = (e.currentTarget as HTMLTextAreaElement).value; }}></textarea>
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
							value={String(editing.values[field.name] ?? '')}
							oninput={(e) => { if (editing) editing.values[field.name] = (e.currentTarget as HTMLInputElement).value; }}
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
		<table class="iikiti-admin-table">
			<thead><tr><th>Title</th><th>Path</th><th>Status</th><th>Actions</th></tr></thead>
			<tbody>
				{#each items as item (item.id)}
					<tr>
						<td><strong>{item.title}</strong></td>
						<td><code>{item.path ? `/${item.path}` : '—'}</code></td>
						<td>{item.isPublished ? 'Published' : item.publishState || 'Draft'}</td>
						<td style="display:flex;gap:6px;flex-wrap:wrap;">
							<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => startEdit(item)}>Edit</button>
							{#if contentType?.isPublishable !== false && !item.isPublished}
								<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => publishEntry(item)}>Publish</button>
							{/if}
							{#if item.editorUrl}
								<a class="iikiti-btn iikiti-btn--small" href={item.editorUrl} target="_blank" rel="noopener noreferrer">Edit Blocks</a>
							{/if}
							<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => deleteEntry(item)}>Delete</button>
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{/if}
</div>
