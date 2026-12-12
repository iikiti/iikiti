<script>
	/**
	 * Dynamic, schema-driven JSON-LD field control for the Page Editor sidebar.
	 * Renders inputs for any built-in, plugin-provided, or Admin UI custom schema
	 * from `window.iikiti.config.structuredDataSchemas`, plus a safe text-only
	 * live JSON-LD preview.
	 */
	export let value = {};
	export let field = {};
	export let onChange = () => {};

	const BLOCKED_KEYS = new Set(['__proto__', 'constructor', 'prototype']);

	$: schema = field?.schema ?? null;
	$: fields = schema?.fields ?? {};
	$: fieldEntries = Object.entries(fields);
	$: rawData = value && typeof value === 'object' && !Array.isArray(value) ? value : {};
	$: data = Object.fromEntries(
		Object.entries(rawData).filter(([k]) => !BLOCKED_KEYS.has(k) && Object.prototype.hasOwnProperty.call(fields, k)),
	);
	$: {
		const rawKeys = Object.keys(rawData);
		if (schema && rawKeys.some((k) => !Object.prototype.hasOwnProperty.call(fields, k))) {
			onChange(data);
		}
	}
	$: previewJson = JSON.stringify(
		{
			'@type': Array.isArray(schema?.schemaTypes) && schema.schemaTypes[0] ? schema.schemaTypes[0] : 'Thing',
			...data,
		},
		null,
		2,
	);

	let showPreview = false;

	function updateField(key, nextValue) {
		if (BLOCKED_KEYS.has(key) || !Object.prototype.hasOwnProperty.call(fields, key)) {
			return;
		}
		const next = { ...data };
		if (nextValue === '' || nextValue === null || nextValue === undefined || (Array.isArray(nextValue) && nextValue.length === 0)) {
			delete next[key];
		} else {
			next[key] = nextValue;
		}
		onChange(next);
	}

	function listItems(key) {
		return Array.isArray(data[key]) ? data[key] : [];
	}

	function updateListItem(key, idx, val) {
		const items = [...listItems(key)];
		items[idx] = val;
		updateField(key, items);
	}

	function addListItem(key) {
		updateField(key, [...listItems(key), '']);
	}

	function removeListItem(key, idx) {
		const items = listItems(key).filter((_, i) => i !== idx);
		updateField(key, items);
	}

	function repeaterRows(key) {
		return Array.isArray(data[key]) ? data[key] : [];
	}

	function updateRepeaterField(key, idx, subKey, val) {
		const rows = repeaterRows(key).map((row, i) => (i === idx ? { ...(row && typeof row === 'object' ? row : {}), [subKey]: val } : row));
		updateField(key, rows);
	}

	function addRepeaterRow(key, subFields) {
		const emptyRow = {};
		for (const subKey of Object.keys(subFields ?? {})) {
			emptyRow[subKey] = '';
		}
		updateField(key, [...repeaterRows(key), emptyRow]);
	}

	function removeRepeaterRow(key, idx) {
		const rows = repeaterRows(key).filter((_, i) => i !== idx);
		updateField(key, rows);
	}
</script>

{#if schema && fieldEntries.length > 0}
	<div class="iikiti-schema-data-control">
		{#if schema.description}
			<p class="iikiti-schema-desc">{schema.description}</p>
		{/if}

		{#each fieldEntries as [key, def]}
			<div class="iikiti-schema-field">
				{#if def.type === 'boolean'}
					<label class="iikiti-schema-checkbox" for={`schema-field-${key}`}>
						<input
							id={`schema-field-${key}`}
							type="checkbox"
							checked={data[key] === true}
							on:change={(e) => updateField(key, e.currentTarget.checked)}
						/>
						<span>{def.label ?? key}</span>
					</label>
				{:else}
					{#if def.type === 'string_list' || def.type === 'url_list' || def.type === 'repeater'}
						<span class="iikiti-schema-label">
							{def.label ?? key}
							{#if def.required}
								<span class="iikiti-schema-req">*</span>
							{/if}
						</span>
					{:else}
						<label class="iikiti-schema-label" for={`schema-field-${key}`}>
							{def.label ?? key}
							{#if def.required}
								<span class="iikiti-schema-req">*</span>
							{/if}
						</label>
					{/if}

				{#if def.type === 'textarea'}
					<textarea
						id={`schema-field-${key}`}
						rows="3"
						placeholder={def.placeholder ?? ''}
						value={typeof data[key] === 'string' ? data[key] : ''}
						on:input={(e) => updateField(key, e.currentTarget.value)}
					></textarea>
				{:else if def.type === 'select'}
					<select
						id={`schema-field-${key}`}
						value={typeof data[key] === 'string' ? data[key] : ''}
						on:change={(e) => updateField(key, e.currentTarget.value)}
					>
						<option value="">Default</option>
						{#each Object.entries(def.options ?? {}) as [optVal, optLabel]}
							<option value={optVal}>{optLabel}</option>
						{/each}
					</select>
				{:else if def.type === 'string_list' || def.type === 'url_list'}
					<div class="iikiti-schema-list">
						{#each listItems(key) as item, idx}
							<div class="iikiti-schema-list-row">
								<input
									type={def.type === 'url_list' ? 'url' : 'text'}
									placeholder={def.type === 'url_list' ? 'https://...' : (def.placeholder ?? '')}
									value={typeof item === 'string' ? item : ''}
									on:input={(e) => updateListItem(key, idx, e.currentTarget.value)}
								/>
								<button type="button" class="iikiti-schema-btn-remove" on:click={() => removeListItem(key, idx)}>Remove</button>
							</div>
						{/each}
						<button type="button" class="iikiti-schema-btn-add" on:click={() => addListItem(key)}>+ Add item</button>
					</div>
				{:else if def.type === 'repeater'}
					<div class="iikiti-schema-repeater">
						{#each repeaterRows(key) as row, idx}
							<div class="iikiti-schema-repeater-row">
								<div class="iikiti-schema-repeater-head">
									<span>{def.itemLabel ?? 'Item'} #{idx + 1}</span>
									<button type="button" class="iikiti-schema-btn-remove" on:click={() => removeRepeaterRow(key, idx)}>Remove</button>
								</div>
								{#each Object.entries(def.fields ?? {}) as [subKey, subDef]}
									<div class="iikiti-schema-subfield">
										<label for={`schema-rep-${key}-${idx}-${subKey}`}>{subDef.label ?? subKey}</label>
										{#if subDef.type === 'textarea'}
											<textarea
												id={`schema-rep-${key}-${idx}-${subKey}`}
												rows="2"
												value={typeof row?.[subKey] === 'string' ? row[subKey] : ''}
												on:input={(e) => updateRepeaterField(key, idx, subKey, e.currentTarget.value)}
											></textarea>
										{:else}
											<input
												id={`schema-rep-${key}-${idx}-${subKey}`}
												type={subDef.type === 'url' ? 'url' : 'text'}
												value={typeof row?.[subKey] === 'string' ? row[subKey] : ''}
												on:input={(e) => updateRepeaterField(key, idx, subKey, e.currentTarget.value)}
											/>
										{/if}
									</div>
								{/each}
							</div>
						{/each}
						<button type="button" class="iikiti-schema-btn-add" on:click={() => addRepeaterRow(key, def.fields)}>
							+ Add {def.itemLabel ?? 'item'}
						</button>
					</div>
				{:else}
					<input
						id={`schema-field-${key}`}
						type={def.type === 'url' ? 'url' : def.type === 'date' ? 'date' : 'text'}
						placeholder={def.placeholder ?? ''}
						value={typeof data[key] === 'string' || typeof data[key] === 'number' ? String(data[key]) : ''}
						on:input={(e) => updateField(key, e.currentTarget.value)}
					/>
				{/if}
				{/if}
			</div>
		{/each}

		<div class="iikiti-schema-preview-wrap">
			<button type="button" class="iikiti-schema-preview-toggle" on:click={() => (showPreview = !showPreview)}>
				{showPreview ? 'Hide JSON-LD preview' : 'Show JSON-LD preview'}
			</button>
			{#if showPreview}
				<pre class="iikiti-schema-preview"><code>{previewJson}</code></pre>
			{/if}
		</div>
	</div>
{/if}

<style>
	.iikiti-schema-data-control {
		display: flex;
		flex-direction: column;
		gap: 0.65rem;
	}
	.iikiti-schema-desc {
		margin: 0;
		font-size: 0.78rem;
		opacity: 0.75;
	}
	.iikiti-schema-field,
	.iikiti-schema-subfield {
		display: flex;
		flex-direction: column;
		gap: 0.25rem;
	}
	.iikiti-schema-label {
		font-size: 0.8rem;
		font-weight: 500;
	}
	.iikiti-schema-req {
		color: #dc2626;
		margin-left: 0.15rem;
	}
	.iikiti-schema-data-control input[type='text'],
	.iikiti-schema-data-control input[type='url'],
	.iikiti-schema-data-control input[type='date'],
	.iikiti-schema-data-control textarea,
	.iikiti-schema-data-control select {
		width: 100%;
		padding: 0.35rem 0.5rem;
		font-size: 0.82rem;
		border: 1px solid var(--border-color, #d4d4d8);
		border-radius: 0.35rem;
		background: transparent;
		color: inherit;
	}
	.iikiti-schema-checkbox {
		display: inline-flex;
		align-items: center;
		gap: 0.4rem;
		font-size: 0.82rem;
	}
	.iikiti-schema-list,
	.iikiti-schema-repeater {
		display: flex;
		flex-direction: column;
		gap: 0.45rem;
	}
	.iikiti-schema-list-row {
		display: flex;
		gap: 0.35rem;
		align-items: center;
	}
	.iikiti-schema-repeater-row {
		border: 1px solid var(--border-color, #d4d4d8);
		border-radius: 0.35rem;
		padding: 0.5rem;
		display: flex;
		flex-direction: column;
		gap: 0.4rem;
	}
	.iikiti-schema-repeater-head {
		display: flex;
		justify-content: space-between;
		align-items: center;
		font-size: 0.75rem;
		font-weight: 600;
	}
	.iikiti-schema-btn-add,
	.iikiti-schema-btn-remove,
	.iikiti-schema-preview-toggle {
		font-size: 0.75rem;
		padding: 0.2rem 0.5rem;
		border-radius: 0.3rem;
		border: 1px solid var(--border-color, #d4d4d8);
		background: transparent;
		color: inherit;
		cursor: pointer;
		align-self: flex-start;
	}
	.iikiti-schema-preview {
		margin: 0.4rem 0 0;
		padding: 0.5rem;
		font-size: 0.72rem;
		overflow-x: auto;
		border: 1px solid var(--border-color, #d4d4d8);
		border-radius: 0.35rem;
	}
</style>
