<script lang="ts">
	interface SourceTypeInfo {
		sourceType: string;
		label: string;
		count: number;
		fields: string[];
	}
	interface TaxInfo {
		slug: string;
		label: string;
		count: number;
		hierarchical: boolean;
	}
	interface ContentTypeInfo {
		slug: string;
		label: string;
	}

	let {
		sourceTypes = [],
		taxonomies = [],
		mediaCount = 0,
		warnings = [],
		contentTypes = [],
		submitting = false,
		onBack,
		onPreview,
	}: {
		sourceTypes: SourceTypeInfo[];
		taxonomies: TaxInfo[];
		mediaCount: number;
		warnings: string[];
		contentTypes: ContentTypeInfo[];
		submitting: boolean;
		onBack: () => void;
		onPreview: (mapping: Record<string, unknown>, options: Record<string, unknown>) => void;
	} = $props();

	let typeTargets = $state<Record<string, { enabled: boolean; targetType: string; contentTypeSlug: string; preserveHierarchy: boolean }>>({});
	let taxTargets = $state<Record<string, { enabled: boolean; targetSlug: string; label: string; hierarchical: boolean }>>({});
	let conflictMode = $state('upsert');

	$effect(() => {
		for (const st of sourceTypes) {
			if (!typeTargets[st.sourceType]) {
				typeTargets[st.sourceType] = {
					enabled: true,
					targetType: 'page',
					contentTypeSlug: contentTypes[0]?.slug ?? '',
					preserveHierarchy: true,
				};
			}
		}
		for (const tax of taxonomies) {
			if (!taxTargets[tax.slug]) {
				taxTargets[tax.slug] = {
					enabled: true,
					targetSlug: tax.slug,
					label: tax.label,
					hierarchical: tax.hierarchical,
				};
			}
		}
	});

	function handlePreview() {
		onPreview(
			{
				typeMappings: typeTargets,
				taxonomyMappings: taxTargets,
			},
			{ conflictMode },
		);
	}
</script>

<div class="imp-panel">
	<h2 class="imp-heading">2. Map Content Types &amp; Taxonomies</h2>
	<p class="imp-meta">Detected {mediaCount} media reference(s).</p>

	{#each warnings as w}
		<div class="imp-alert">{w}</div>
	{/each}

	<table class="imp-table">
		<thead>
			<tr>
				<th>Include</th>
				<th>Source Type</th>
				<th>Count</th>
				<th>Target</th>
				<th>Custom Content Type</th>
			</tr>
		</thead>
		<tbody>
			{#each sourceTypes as st (st.sourceType)}
				{#if typeTargets[st.sourceType]}
					<tr>
						<td><input type="checkbox" bind:checked={typeTargets[st.sourceType].enabled} /></td>
						<td><strong>{st.label}</strong> <code>({st.sourceType})</code></td>
						<td>{st.count}</td>
						<td>
							<select bind:value={typeTargets[st.sourceType].targetType}>
								<option value="page">CMS Page</option>
								{#if contentTypes.length > 0}
									<option value="custom_content">Custom Content Entry</option>
								{/if}
							</select>
						</td>
						<td>
							{#if typeTargets[st.sourceType].targetType === 'custom_content'}
								<select bind:value={typeTargets[st.sourceType].contentTypeSlug}>
									{#each contentTypes as ct (ct.slug)}
										<option value={ct.slug}>{ct.label}</option>
									{/each}
								</select>
							{:else}
								<label><input type="checkbox" bind:checked={typeTargets[st.sourceType].preserveHierarchy} /> Preserve hierarchy</label>
							{/if}
						</td>
					</tr>
				{/if}
			{/each}
		</tbody>
	</table>

	{#if taxonomies.length > 0}
		<h3>Taxonomies</h3>
		<table class="imp-table">
			<thead>
				<tr>
					<th>Include</th>
					<th>Source Taxonomy</th>
					<th>Terms</th>
					<th>Target Slug</th>
					<th>Hierarchical</th>
				</tr>
			</thead>
			<tbody>
				{#each taxonomies as tax (tax.slug)}
					{#if taxTargets[tax.slug]}
						<tr>
							<td><input type="checkbox" bind:checked={taxTargets[tax.slug].enabled} /></td>
							<td>{tax.label}</td>
							<td>{tax.count}</td>
							<td><input type="text" bind:value={taxTargets[tax.slug].targetSlug} /></td>
							<td><input type="checkbox" bind:checked={taxTargets[tax.slug].hierarchical} /></td>
						</tr>
					{/if}
				{/each}
			</tbody>
		</table>
	{/if}

	<div class="imp-row">
		<label for="imp-conflict">Conflict handling:</label>
		<select id="imp-conflict" bind:value={conflictMode}>
			<option value="upsert">Upsert existing mapped/matched items</option>
			<option value="create">Always create new entries</option>
		</select>
	</div>

	<div class="imp-actions">
		<button type="button" class="imp-btn-secondary" onclick={onBack}>Back</button>
		<button type="button" class="imp-btn-primary" disabled={submitting} onclick={handlePreview}>
			{submitting ? 'Running dry-run…' : 'Run Dry-Run Preview'}
		</button>
	</div>
</div>

<style>
	.imp-panel { display: grid; gap: 1rem; }
	.imp-heading { margin: 0; font-size: 1.15rem; }
	.imp-meta { margin: 0; color: #4b5563; font-size: 0.9rem; }
	.imp-alert { padding: 0.65rem 0.85rem; border-radius: 6px; background: #fef3c7; color: #92400e; font-size: 0.9rem; }
	.imp-table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
	.imp-table th, .imp-table td { text-align: left; padding: 0.5rem; border-bottom: 1px solid #e5e7eb; }
	.imp-row { display: flex; align-items: center; gap: 0.75rem; }
	.imp-actions { display: flex; justify-content: space-between; }
	.imp-btn-primary { padding: 0.55rem 1rem; border: none; border-radius: 6px; background: #2563eb; color: #fff; font-weight: 600; cursor: pointer; }
	.imp-btn-secondary { padding: 0.55rem 1rem; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; cursor: pointer; }
</style>
