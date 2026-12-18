<script lang="ts">
	let {
		preview,
		submitting = false,
		onBack,
		onExecute,
	}: {
		preview: Record<string, any>;
		submitting: boolean;
		onBack: () => void;
		onExecute: () => void;
	} = $props();

	const counts = $derived(preview?.counts ?? {});
	const collisions = $derived(preview?.collisions ?? []);
	const validationErrors = $derived(preview?.validationErrors ?? []);
	const warnings = $derived(preview?.warnings ?? []);
	const samples = $derived(preview?.samples ?? []);
	const plannedRedirects = $derived(preview?.plannedRedirects ?? []);
</script>

<div class="imp-panel">
	<h2 class="imp-heading">3. Dry-Run Preview (Zero Database Writes)</h2>

	<div class="imp-cards">
		<div class="imp-card"><strong>{counts.content ?? 0}</strong><span>Content items</span></div>
		<div class="imp-card"><strong>{counts.media ?? 0}</strong><span>Media assets</span></div>
		<div class="imp-card"><strong>{counts.taxonomies ?? 0} / {counts.taxonomyTerms ?? 0}</strong><span>Taxonomies / Terms</span></div>
		<div class="imp-card"><strong>{counts.redirects ?? 0}</strong><span>Planned 301s</span></div>
	</div>

	{#each warnings as w}
		<div class="imp-alert">{w}</div>
	{/each}

	{#if validationErrors.length > 0}
		<div class="imp-error">
			<strong>Validation Errors ({validationErrors.length})</strong>
			<ul>
				{#each validationErrors.slice(0, 10) as err}
					<li><code>{err.sourceId}</code>: {err.message}</li>
				{/each}
			</ul>
		</div>
	{/if}

	{#if collisions.length > 0}
		<div class="imp-alert">
			<strong>Existing Route Collisions ({collisions.length})</strong> — PagePathManager will enforce unique slugs during import.
		</div>
	{/if}

	{#if samples.length > 0}
		<h3>Sample Transformed Items</h3>
		<table class="imp-table">
			<thead>
				<tr><th>Title</th><th>Slug</th><th>Target</th><th>Status</th><th>Blocks</th><th>Legacy Path</th></tr>
			</thead>
			<tbody>
				{#each samples as s}
					<tr>
						<td>{s.title}</td>
						<td><code>{s.slug}</code></td>
						<td>{s.targetType}{s.contentTypeSlug ? ':' + s.contentTypeSlug : ''}</td>
						<td>{s.status}</td>
						<td>{s.blockCount} ({(s.blockTypes ?? []).join(', ')})</td>
						<td><code>{s.legacyPath ?? '—'}</code></td>
					</tr>
				{/each}
			</tbody>
		</table>
	{/if}

	{#if plannedRedirects.length > 0}
		<h3>Planned Legacy 301 Redirects (showing first {plannedRedirects.length})</h3>
		<ul class="imp-redir-list">
			{#each plannedRedirects as r}
				<li><code>{r.oldPath}</code> → 301 ({r.targetType})</li>
			{/each}
		</ul>
	{/if}

	<div class="imp-actions">
		<button type="button" class="imp-btn-secondary" onclick={onBack}>Back to Mapping</button>
		<button type="button" class="imp-btn-primary" disabled={submitting} onclick={onExecute}>
			{submitting ? 'Starting Import…' : 'Execute Import'}
		</button>
	</div>
</div>

<style>
	.imp-panel { display: grid; gap: 1rem; }
	.imp-heading { margin: 0; font-size: 1.15rem; }
	.imp-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0.75rem; }
	.imp-card { display: grid; padding: 0.85rem; border: 1px solid #e5e7eb; border-radius: 8px; background: #f9fafb; }
	.imp-card strong { font-size: 1.35rem; }
	.imp-card span { font-size: 0.85rem; color: #6b7280; }
	.imp-alert { padding: 0.65rem 0.85rem; border-radius: 6px; background: #fef3c7; color: #92400e; font-size: 0.9rem; }
	.imp-error { padding: 0.65rem 0.85rem; border-radius: 6px; background: #fee2e2; color: #991b1b; font-size: 0.9rem; }
	.imp-table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
	.imp-table th, .imp-table td { text-align: left; padding: 0.45rem; border-bottom: 1px solid #e5e7eb; }
	.imp-redir-list { margin: 0; padding-left: 1.25rem; font-size: 0.85rem; }
	.imp-actions { display: flex; justify-content: space-between; }
	.imp-btn-primary { padding: 0.55rem 1rem; border: none; border-radius: 6px; background: #16a34a; color: #fff; font-weight: 600; cursor: pointer; }
	.imp-btn-secondary { padding: 0.55rem 1rem; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; cursor: pointer; }
</style>
