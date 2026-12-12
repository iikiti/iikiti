<script lang="ts">
	import { editorConfig } from '../state.js';

	export interface DynamicVariableItem {
		namespace: string;
		key: string;
		fullKey: string;
		token: string;
		label: string;
		group: string;
		description?: string;
		supportedFormats?: string[];
		exampleValue?: string;
	}

	interface Props {
		onInsert: (token: string, format: string, label: string) => void;
		disabled?: boolean;
	}

	let { onInsert, disabled = false }: Props = $props();
	let open = $state(false);
	let query = $state('');
	let selectedFormat = $state('plain');

	const variables = $derived.by((): DynamicVariableItem[] => {
		const cfg = ($editorConfig as Record<string, any>)?.dynamicVariables;
		if (Array.isArray(cfg)) return cfg;
		const winCfg = (globalThis as any)?.window?.iikiti?.config?.dynamicVariables;
		return Array.isArray(winCfg) ? winCfg : [];
	});

	const grouped = $derived.by(() => {
		const q = query.trim().toLowerCase();
		const filtered = q
			? variables.filter(
					(v) =>
						v.label.toLowerCase().includes(q) ||
						v.fullKey.toLowerCase().includes(q) ||
						v.group.toLowerCase().includes(q),
				)
			: variables;
		const map = new Map<string, DynamicVariableItem[]>();
		for (const item of filtered) {
			const group = item.group || 'General';
			const list = map.get(group) ?? [];
			list.push(item);
			map.set(group, list);
		}
		return Array.from(map.entries());
	});

	function pick(item: DynamicVariableItem) {
		const formats = item.supportedFormats ?? ['plain'];
		const fmt = formats.includes(selectedFormat) ? selectedFormat : 'plain';
		onInsert(item.fullKey, fmt, item.label);
		open = false;
		query = '';
	}
</script>

{#if variables.length > 0}
	<div class="iikiti-var-picker">
		<button
			type="button"
			class="iikiti-var-picker__trigger"
			title="Insert dynamic variable"
			aria-label="Insert dynamic variable"
			aria-expanded={open}
			{disabled}
			onclick={() => (open = !open)}
		>
			&#123;x&#125;
		</button>
		{#if open}
			<div class="iikiti-var-picker__popover" role="dialog" aria-label="Dynamic variables">
				<input
					type="search"
					class="iikiti-var-picker__search"
					placeholder="Search variables…"
					bind:value={query}
					onkeydown={(e) => {
						if (e.key === 'Escape') open = false;
					}}
				/>
				<select class="iikiti-var-picker__search" aria-label="Variable format" bind:value={selectedFormat}>
					<option value="plain">Plain text</option>
					<option value="tel">Clickable Phone (tel:)</option>
					<option value="mailto">Clickable Email (mailto:)</option>
					<option value="address_inline">Address (inline)</option>
					<option value="address_multiline">Address (multi-line)</option>
					<option value="microdata">Schema Microdata</option>
				</select>
				<div class="iikiti-var-picker__list">
					{#if grouped.length === 0}
						<p class="iikiti-var-picker__empty">No matching variables.</p>
					{:else}
						{#each grouped as [groupName, items] (groupName)}
							<div class="iikiti-var-picker__group">
								<div class="iikiti-var-picker__group-title">{groupName}</div>
								{#each items as item (item.fullKey)}
									<button
										type="button"
										class="iikiti-var-picker__item"
										onclick={() => pick(item)}
									>
										<span class="iikiti-var-picker__item-label">{item.label}</span>
										<span class="iikiti-var-picker__item-token">{item.token}</span>
									</button>
								{/each}
							</div>
						{/each}
					{/if}
				</div>
			</div>
		{/if}
	</div>
{/if}
