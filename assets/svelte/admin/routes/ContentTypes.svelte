<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import PageHeader from '$components/PageHeader.svelte';
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';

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
		deprecated?: boolean;
		deprecatedInVersion?: number | null;
		isNew?: boolean;
	}

	interface SchemaOp {
		type: 'rename' | 'coerce' | 'backfill' | 'deprecate' | 'undeprecate' | 'drop';
		field?: string;
		from?: string;
		to?: string;
		toType?: string;
		onFailure?: 'abort' | 'null' | 'default' | 'keep';
		value?: unknown;
		when?: 'empty' | 'invalid' | 'empty_or_invalid';
		purgeOrphans?: boolean;
		bypassGracePeriod?: boolean;
		valueMap?: Record<string, unknown>;
	}

	interface ImpactReport {
		contentTypeId: number;
		slug: string;
		currentVersion: number;
		nextVersion: number;
		changes: Array<{ field: string; kind: string; severity: string; summary: string; details?: Record<string, unknown> }>;
		totalEntries: number;
		entriesBySite: Record<string, number>;
		orphanProperties: Record<string, number>;
		validationFailures: Record<string, { failed: number; samples: Array<{ entryId: number; title: string; siteId: number; reason: string }> }>;
		scanComplete: boolean;
		queryBlockReferences: Array<{ contextType: string; contextId: number; siteId: number; draft: boolean; path: string; fields: string[] }>;
		referencesTruncated: boolean;
		requiresConfirmation: boolean;
		impactToken: string | null;
	}

	interface MigrationRun {
		id: number;
		fromVersion: number;
		toVersion: number;
		status: string;
		affectedEntries: number;
		affectedValues: number;
		failedValues: number;
		prunedAt: string | null;
		createdAt: string;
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

	let editingSchema = $state<{
		ct: ContentTypeItem;
		fields: FieldDef[];
		operations: SchemaOp[];
		runs: MigrationRun[];
		activeRunId: number | null;
	} | null>(null);

	let impactReport = $state<ImpactReport | null>(null);
	let impactDialogEl = $state<HTMLDialogElement | null>(null);
	let rewriteReferences = $state<'none' | 'draft_only' | 'draft_and_published'>('none');
	let driftReport = $state<Record<string, any> | null>(null);

	async function checkDrift(item: ContentTypeItem) {
		error = '';
		notice = '';
		try {
			driftReport = await api.get<Record<string, any>>(`/admin/content-types/${item.id}/schema/check`);
		} catch (err) {
			error = err instanceof Error ? err.message : 'Drift check failed';
		}
	}

	async function openSchemaEditor(item: ContentTypeItem) {
		error = '';
		notice = '';
		rewriteReferences = 'none';
		const clonedFields = (item.fields ?? []).map((f) => ({
			...f,
			optionsText: Array.isArray(f.options) ? f.options.join(', ') : '',
		}));
		editingSchema = { ct: item, fields: clonedFields, operations: [], runs: [], activeRunId: null };
		try {
			const res = await api.get<{ items?: MigrationRun[] }>(`/admin/content-types/${item.id}/schema-migrations`);
			if (editingSchema && editingSchema.ct.id === item.id) {
				editingSchema.runs = Array.isArray(res?.items) ? res.items : [];
			}
		} catch {
			// History load is best-effort
		}
	}

	function upsertOp(op: SchemaOp) {
		if (!editingSchema) return;
		const key = op.type === 'rename' ? op.from : op.field;
		editingSchema.operations = [
			...editingSchema.operations.filter((o) => (o.type === 'rename' ? o.from : o.field) !== key),
			op,
		];
	}

	function renameField(idx: number) {
		if (!editingSchema) return;
		const field = editingSchema.fields[idx];
		const nextName = window.prompt(`Rename field "${field.name}" to (snake_case):`, field.name)?.trim().toLowerCase();
		if (!nextName || nextName === field.name) return;
		const origName = field.name;
		editingSchema.fields[idx] = { ...field, name: nextName };
		upsertOp({ type: 'rename', from: origName, to: nextName });
	}

	function coerceFieldType(idx: number, nextType: string) {
		if (!editingSchema) return;
		const field = editingSchema.fields[idx];
		if (nextType === field.type) return;
		editingSchema.fields[idx] = { ...field, type: nextType };
		upsertOp({ type: 'coerce', field: field.name, toType: nextType, onFailure: 'abort' });
	}

	function backfillField(idx: number) {
		if (!editingSchema) return;
		const field = editingSchema.fields[idx];
		const rawVal = window.prompt(`Default backfill value for "${field.name}" (applied to empty entries):`, '');
		if (rawVal === null) return;
		const val = field.type === 'number' ? Number(rawVal) : field.type === 'boolean' ? rawVal === 'true' : rawVal;
		upsertOp({ type: 'backfill', field: field.name, value: val, when: 'empty' });
		notice = `Queued backfill for "${field.name}".`;
	}

	function toggleDeprecate(idx: number) {
		if (!editingSchema) return;
		const field = editingSchema.fields[idx];
		const nextDep = !field.deprecated;
		editingSchema.fields[idx] = { ...field, deprecated: nextDep, required: nextDep ? false : field.required };
		upsertOp({ type: nextDep ? 'deprecate' : 'undeprecate', field: field.name });
	}

	function dropField(idx: number) {
		if (!editingSchema) return;
		const field = editingSchema.fields[idx];
		if (!field.deprecated || !field.deprecatedInVersion || field.deprecatedInVersion >= editingSchema.ct.schemaVersion + 1) {
			error = `Field "${field.name}" must be deprecated in an earlier schema version before dropping.`;
			return;
		}
		editingSchema.fields = editingSchema.fields.filter((_, i) => i !== idx);
		upsertOp({ type: 'drop', field: field.name });
	}

	function serializeEditingFields(): Array<Record<string, unknown>> {
		if (!editingSchema) return [];
		return editingSchema.fields.map((f) => {
			const out: Record<string, unknown> = {
				name: f.name,
				label: f.label,
				type: f.type,
				required: f.deprecated ? false : f.required,
				localized: f.localized,
				searchable: f.localized ? f.searchable : false,
				filterable: f.filterable,
				sortable: f.localized ? f.sortable : false,
				deprecated: Boolean(f.deprecated),
				deprecatedInVersion: f.deprecatedInVersion ?? null,
			};
			if (f.type === 'select' || f.type === 'multiselect') {
				out.options = (f.optionsText ?? '').split(',').map((s) => s.trim()).filter(Boolean);
			}
			return out;
		});
	}

	async function runDryRunAndPrompt() {
		if (!editingSchema || saving) return;
		saving = true;
		error = '';
		notice = '';
		try {
			const report = await api.post<ImpactReport>(`/admin/content-types/${editingSchema.ct.id}/schema/dry-run`, {
				fields: serializeEditingFields(),
				operations: editingSchema.operations,
				expectedSchemaVersion: editingSchema.ct.schemaVersion,
				rewriteReferences,
			});
			impactReport = report;
			if (!report.requiresConfirmation) {
				await applySchemaChange(report.impactToken);
			} else {
				impactDialogEl?.showModal();
			}
		} catch (err: any) {
			error = err instanceof Error ? err.message : 'Dry-run impact analysis failed';
		} finally {
			saving = false;
		}
	}

	async function applySchemaChange(impactToken: string | null) {
		if (!editingSchema) return;
		saving = true;
		error = '';
		try {
			const res = await api.put<any>(`/admin/content-types/${editingSchema.ct.id}`, {
				fields: serializeEditingFields(),
				operations: editingSchema.operations,
				expectedSchemaVersion: editingSchema.ct.schemaVersion,
				impactToken,
				rewriteReferences,
			});
			impactDialogEl?.close();
			impactReport = null;
			if (res?.status === 'queued' && res?.runId) {
				editingSchema.activeRunId = res.runId;
				notice = `Schema migration #${res.runId} queued in background (batch job #${res.batchJobId}).`;
			} else {
				notice = `Schema updated to v${res?.schemaVersion ?? editingSchema.ct.schemaVersion + 1}.`;
				editingSchema = null;
				await load();
			}
		} catch (err: any) {
			error = err instanceof Error ? err.message : 'Schema migration failed';
		} finally {
			saving = false;
		}
	}

	async function cancelActiveRun() {
		if (!editingSchema?.activeRunId) return;
		try {
			await api.post(`/admin/content-types/${editingSchema.ct.id}/schema-migrations/${editingSchema.activeRunId}/cancel`, {});
			notice = `Cancelled migration #${editingSchema.activeRunId}.`;
			editingSchema.activeRunId = null;
		} catch (err) {
			error = err instanceof Error ? err.message : 'Cancel failed';
		}
	}

	async function restoreRun(runId: number) {
		if (!editingSchema) return;
		error = '';
		try {
			await api.post(`/admin/content-types/${editingSchema.ct.id}/schema-migrations/${runId}/restore`, {});
		} catch (err: any) {
			if (err?.status === 409 && err?.data?.impactToken) {
				const mod = err.data.modifiedSinceRun ?? 0;
				if (!window.confirm(`Restore schema from run #${runId}? ${mod} entry/entries were modified since this run and may be overwritten.`)) {
					return;
				}
				try {
					await api.post(`/admin/content-types/${editingSchema.ct.id}/schema-migrations/${runId}/restore`, {
						impactToken: err.data.impactToken,
					});
					notice = `Restored schema from run #${runId}.`;
					editingSchema = null;
					await load();
				} catch (restoreErr) {
					error = restoreErr instanceof Error ? restoreErr.message : 'Restore failed';
				}
				return;
			}
			error = err instanceof Error ? err.message : 'Restore failed';
		}
	}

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
		{#snippet labelCell(item: ContentTypeItem)}
			<strong>{item.label}</strong>
		{/snippet}

		{#snippet logicalTypeCell(item: ContentTypeItem)}
			<code>{item.logicalType}</code>
		{/snippet}

		{#snippet actionsCell(item: ContentTypeItem)}
			<div style="display:flex;gap:6px;">
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => openSchemaEditor(item)}>Edit Schema (v{item.schemaVersion})</button>
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => checkDrift(item)}>Check Drift</button>
				<a class="iikiti-btn iikiti-btn--small" href="#/content/entries/{item.slug}">Entries</a>
				<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => remove(item)}>Delete</button>
			</div>
		{/snippet}

		{@const columns: DataTableColumn<ContentTypeItem>[] = [
			{ key: 'label', label: 'Label', cell: labelCell },
			{ key: 'logicalType', label: 'Slug / Logical Type', cell: logicalTypeCell },
			{
				key: 'routePrefix',
				label: 'Route Prefix',
				sortValue: (row) => (row.hasPublicRoutes ? `/${row.routePrefix || row.slug}` : ''),
				render: (_v, row) => (row.hasPublicRoutes ? `/${row.routePrefix || row.slug}` : '—'),
			},
			{
				key: 'fields',
				label: 'Fields',
				sortValue: (row) => row.fields?.length ?? 0,
				render: (_v, row) => String(row.fields?.length ?? 0),
			},
			{ key: 'actions', label: 'Actions', sortable: false, cell: actionsCell },
		]}

		<DataTable
			data={items}
			{columns}
			rowKey={(row) => row.id}
			emptyMessage="No custom content types defined yet."
		/>
	{/if}

	{#if editingSchema}
		<section class="iikiti-admin-card" style="padding:16px;margin-top:16px;display:flex;flex-direction:column;gap:12px;">
			<div style="display:flex;justify-content:space-between;align-items:center;">
				<h2>Schema Editor: {editingSchema.ct.label} (v{editingSchema.ct.schemaVersion})</h2>
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => (editingSchema = null)}>Close</button>
			</div>

			{#if editingSchema.activeRunId}
				<div class="iikiti-admin-banner iikiti-admin-banner--info" role="status" style="display:flex;justify-content:space-between;align-items:center;">
					<span>Background migration #{editingSchema.activeRunId} is running. Entry writes are locked until completion.</span>
					<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={cancelActiveRun}>Cancel Migration</button>
				</div>
			{/if}

			{#each editingSchema.fields as field, idx (idx)}
				<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;padding:6px;border:1px solid var(--border-color,#ddd);border-radius:4px;{field.deprecated ? 'opacity:0.7;' : ''}">
					{#if field.isNew}
						<input type="text" aria-label={`New field ${idx + 1} name`} bind:value={field.name} placeholder="field_name" required />
					{:else}
						<code>{field.name}</code>
					{/if}
					<input type="text" aria-label={`Edit label for ${field.name}`} bind:value={field.label} />
					<select aria-label={`Type for ${field.name}`} value={field.type} onchange={(e) => coerceFieldType(idx, (e.currentTarget as HTMLSelectElement).value)}>
						{#each fieldTypes as ft (ft)}
							<option value={ft}>{ft}</option>
						{/each}
					</select>
					<label><input type="checkbox" bind:checked={field.required} disabled={Boolean(field.deprecated)} /> Req</label>
					{#if !field.isNew}
						<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => renameField(idx)}>Rename</button>
					{/if}
					<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => backfillField(idx)}>Backfill</button>
					{#if !field.isNew}
						<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => toggleDeprecate(idx)}>
							{field.deprecated ? 'Restore' : 'Deprecate'}
						</button>
					{:else}
						<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => { if (editingSchema) editingSchema.fields = editingSchema.fields.filter((_, i) => i !== idx); }}>Remove</button>
					{/if}
					{#if field.deprecated && field.deprecatedInVersion && field.deprecatedInVersion <= editingSchema.ct.schemaVersion}
						<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => dropField(idx)}>Drop</button>
					{/if}
				</div>
			{/each}

			<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => { if (editingSchema) editingSchema.fields = [...editingSchema.fields, { name: `field_${editingSchema.fields.length + 1}`, label: 'New Field', type: 'text', required: false, localized: false, searchable: false, filterable: false, sortable: false, isNew: true }]; }}>+ Add Field</button>
				<label style="display:flex;align-items:center;gap:6px;">
					<span>Reference Rewrite:</span>
					<select bind:value={rewriteReferences}>
						<option value="none">Do not rewrite</option>
						<option value="draft_only">Rewrite drafts only</option>
						<option value="draft_and_published">Rewrite drafts &amp; published</option>
					</select>
				</label>
				<button type="button" class="iikiti-btn iikiti-btn--primary" disabled={saving} onclick={runDryRunAndPrompt}>{saving ? 'Analyzing…' : 'Analyze & Save Schema'}</button>
			</div>

			{#if editingSchema.runs.length > 0}
				{#snippet runActionsCell(run: MigrationRun)}
					{#if editingSchema && (run.status === 'completed' || run.status === 'completed_with_followups') && !run.prunedAt && run.toVersion === editingSchema.ct.schemaVersion}
						<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => restoreRun(run.id)}>Restore</button>
					{:else}
						—
					{/if}
				{/snippet}

				{@const runColumns: DataTableColumn<MigrationRun>[] = [
					{ key: 'id', label: 'Run', render: (v) => `#${v}` },
					{
						key: 'toVersion',
						label: 'Versions',
						render: (_v, row) => `v${row.fromVersion} → v${row.toVersion}`,
					},
					{ key: 'status', label: 'Status' },
					{ key: 'affectedEntries', label: 'Entries' },
					{ key: 'actions', label: 'Actions', sortable: false, cell: runActionsCell },
				]}

				<div>
					<h3>Schema Migration History</h3>
					<DataTable
						data={editingSchema.runs}
						columns={runColumns}
						rowKey={(row) => row.id}
						emptyMessage="No schema migrations yet."
					/>
				</div>
			{/if}
		</section>
	{/if}

	{#if driftReport}
		<section class="iikiti-admin-card" style="padding:16px;margin-top:16px;">
			<div style="display:flex;justify-content:space-between;align-items:center;">
				<h2>Schema Drift Check: {driftReport.slug} (v{driftReport.schemaVersion})</h2>
				<button type="button" class="iikiti-btn iikiti-btn--small" onclick={() => (driftReport = null)}>Close</button>
			</div>
			<p>Status: <strong>{driftReport.hasDrift ? 'Drift Detected' : 'Healthy'}</strong> | Entries: {driftReport.totalEntries} | Orphans: {Object.keys(driftReport.orphanProperties ?? {}).length} | Invalid Fields: {Object.keys(driftReport.invalidValues ?? {}).length} | Broken Refs: {(driftReport.brokenReferences ?? []).length}</p>
		</section>
	{/if}

	<dialog bind:this={impactDialogEl} aria-labelledby="schema-impact-title" onclose={() => (impactReport = null)} style="max-width:680px;width:90%;padding:20px;border-radius:8px;border:1px solid var(--border-color,#ccc);">
		{#if impactReport}
			<h2 id="schema-impact-title">Schema Impact Summary (v{impactReport.currentVersion} → v{impactReport.nextVersion})</h2>
			<p>Total affected entries: <strong>{impactReport.totalEntries}</strong></p>

			<ul>
				{#each impactReport.changes as ch (ch.field + ch.kind)}
					<li><strong>[{ch.severity}]</strong> {ch.summary}</li>
				{/each}
			</ul>

			{#if Object.keys(impactReport.orphanProperties).length > 0}
				<div class="iikiti-admin-banner iikiti-admin-banner--error">
					Orphaned properties detected: {Object.entries(impactReport.orphanProperties).map(([k, v]) => `${k} (${v})`).join(', ')}
				</div>
			{/if}

			{#if impactReport.queryBlockReferences.length > 0}
				<div>
					<strong>Query Block References ({impactReport.queryBlockReferences.length}{impactReport.referencesTruncated ? '+' : ''})</strong>
					<ul>
						{#each impactReport.queryBlockReferences.slice(0, 10) as ref (ref.contextType + ref.contextId + ref.path)}
							<li>{ref.contextType} #{ref.contextId} ({ref.draft ? 'draft' : 'published'}) — fields: {ref.fields.join(', ') || 'type-level'}</li>
						{/each}
					</ul>
				</div>
			{/if}

			<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:16px;">
				<button type="button" class="iikiti-btn" onclick={() => impactDialogEl?.close()}>Cancel</button>
				<button type="button" class="iikiti-btn iikiti-btn--primary" disabled={saving} onclick={() => applySchemaChange(impactReport?.impactToken ?? null)}>
					{saving ? 'Applying…' : 'Confirm & Apply'}
				</button>
			</div>
		{/if}
	</dialog>
</div>
