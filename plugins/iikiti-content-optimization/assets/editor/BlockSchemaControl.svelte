<script lang="ts">
	interface Props {
		field: Record<string, unknown>;
		value: unknown;
		onChange: (value: unknown) => void;
	}

	let { value, onChange }: Props = $props();

	const current = $derived.by(() => {
		const raw = value && typeof value === 'object' ? (value as Record<string, any>) : {};
		return {
			enabled: Boolean(raw.enabled),
			type: typeof raw.type === 'string' ? raw.type : '',
			outputMode: typeof raw.outputMode === 'string' ? raw.outputMode : 'jsonld',
			properties: raw.properties && typeof raw.properties === 'object' ? { ...raw.properties } : {},
		};
	});

	let searchQuery = $state('');
	let searchResults = $state<Array<{ type: string; label: string; isGoogleExtension: boolean }>>([]);
	let typeProperties = $state<Array<{ name: string; label: string; formatHint?: string | null; googleRequired?: boolean; googleRecommended?: boolean }>>([]);
	let validationErrors = $state<string[]>([]);

	$effect(() => {
		searchQuery = current.type;
	});

	async function searchTypes(q: string) {
		try {
			const res = await fetch(`/api/admin/content-optimization/schema-vocabulary/search?q=${encodeURIComponent(q)}&limit=25`, {
				credentials: 'same-origin',
			});
			if (!res.ok) return;
			const data = await res.json();
			searchResults = Array.isArray(data.types) ? data.types : [];
		} catch {
			searchResults = [];
		}
	}

	async function loadTypeProperties(type: string) {
		if (!type) {
			typeProperties = [];
			return;
		}
		try {
			const res = await fetch(`/api/admin/content-optimization/schema-vocabulary/type/${encodeURIComponent(type)}`, {
				credentials: 'same-origin',
			});
			if (!res.ok) return;
			const data = await res.json();
			typeProperties = Array.isArray(data.properties) ? data.properties.slice(0, 40) : [];
		} catch {
			typeProperties = [];
		}
	}

	function patch(next: Record<string, any>) {
		onChange({ ...current, ...next });
	}

	function setProp(name: string, val: string) {
		const nextProps = { ...current.properties };
		if (val === '') {
			delete nextProps[name];
		} else {
			nextProps[name] = val;
		}
		patch({ properties: nextProps });
	}

	$effect(() => {
		if (current.enabled && current.type) {
			void loadTypeProperties(current.type);
		}
	});
</script>

<div class="iikiti-block-schema">
	<label class="iikiti-block-schema__toggle">
		<input
			type="checkbox"
			checked={current.enabled}
			onchange={(e) => patch({ enabled: (e.currentTarget as HTMLInputElement).checked })}
		/>
		<span>Enable Structured Data on this block</span>
	</label>

	{#if current.enabled}
		<div class="iikiti-block-schema__row">
			<label for="iikiti-block-schema-mode">Output format</label>
			<select
				id="iikiti-block-schema-mode"
				value={current.outputMode}
				onchange={(e) => patch({ outputMode: (e.currentTarget as HTMLSelectElement).value })}
			>
				<option value="jsonld">JSON-LD (@graph in &lt;head&gt;)</option>
				<option value="microdata">HTML Microdata (inline attributes)</option>
			</select>
		</div>

		<div class="iikiti-block-schema__row">
			<label for="iikiti-block-schema-search">Schema.org / Google Type</label>
			<input
				id="iikiti-block-schema-search"
				type="search"
				placeholder="Search 900+ types (Dataset, Carousel, HowTo, VideoObject…)"
				value={searchQuery}
				oninput={(e) => {
					searchQuery = (e.currentTarget as HTMLInputElement).value;
					void searchTypes(searchQuery);
				}}
			/>
			{#if searchResults.length > 0}
				<div class="iikiti-block-schema__results">
					{#each searchResults as item (item.type)}
						<button
							type="button"
							onclick={() => {
								patch({ type: item.type });
								searchQuery = item.type;
								searchResults = [];
							}}
						>
							{item.label} {#if item.isGoogleExtension}<em>(Google)</em>{/if}
						</button>
					{/each}
				</div>
			{/if}
		</div>

		{#if typeProperties.length > 0}
			<div class="iikiti-block-schema__props">
				{#each typeProperties as prop (prop.name)}
					<div class="iikiti-block-schema__prop">
						<label for={`schema-prop-${prop.name}`}>
							{prop.label}
							{#if prop.googleRequired}<strong>*</strong>{/if}
						</label>
						<input
							id={`schema-prop-${prop.name}`}
							type="text"
							placeholder={prop.formatHint ? `Format: ${prop.formatHint}` : prop.name}
							value={String(current.properties[prop.name] ?? '')}
							oninput={(e) => setProp(prop.name, (e.currentTarget as HTMLInputElement).value)}
						/>
					</div>
				{/each}
			</div>
		{/if}

		{#if validationErrors.length > 0}
			<ul role="alert">
				{#each validationErrors as err (err)}
					<li>{err}</li>
				{/each}
			</ul>
		{/if}
	{/if}
</div>
