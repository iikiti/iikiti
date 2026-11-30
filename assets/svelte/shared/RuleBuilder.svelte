<script lang="ts">
	import { untrack } from 'svelte';

	export interface RuleItem {
		rule: string;
		priority?: number;
		config: Record<string, unknown>;
	}

	interface RuleMeta {
		name: string;
		label: string;
	}

	interface Props {
		rules: RuleItem[];
		availableRules?: RuleMeta[];
		showPriority?: boolean;
		onchange?: (next: RuleItem[]) => void;
		onvaliditychange?: (valid: boolean) => void;
	}

	let {
		rules = [],
		availableRules = [
			{ name: 'site', label: 'Site' },
			{ name: 'object_type', label: 'Object type' },
			{ name: 'object', label: 'Specific object' },
			{ name: 'taxonomy_term', label: 'Taxonomy term' },
		],
		showPriority = true,
		onchange,
		onvaliditychange,
	}: Props = $props();

	let configDrafts = $state<Record<number, string>>({});
	let configErrors = $state<Record<number, string>>({});

	$effect(() => {
		// Prune stale drafts only when external rules array shrinks, without creating self-referential deps.
		const len = rules.length;
		const [prevDrafts, prevErrors] = untrack(() => [configDrafts, configErrors]);
		let draftsChanged = false;
		let errorsChanged = false;
		const nextDrafts: Record<number, string> = {};
		const nextErrors: Record<number, string> = {};
		for (const k of Object.keys(prevDrafts)) {
			const idx = Number(k);
			if (idx < len) {
				nextDrafts[idx] = prevDrafts[idx];
			} else {
				draftsChanged = true;
			}
		}
		for (const k of Object.keys(prevErrors)) {
			const idx = Number(k);
			if (idx < len) {
				nextErrors[idx] = prevErrors[idx];
			} else {
				errorsChanged = true;
			}
		}
		if (draftsChanged) configDrafts = nextDrafts;
		if (errorsChanged) configErrors = nextErrors;
		untrack(() => onvaliditychange?.(Object.keys(nextErrors).length === 0));
	});

	function emit(next: RuleItem[]) {
		onchange?.(next);
	}

	function addRule() {
		const defaultRule = availableRules[0]?.name ?? 'all';
		emit([...rules, { rule: defaultRule, ...(showPriority ? { priority: 0 } : {}), config: {} }]);
	}

	function removeRule(idx: number) {
		configDrafts = {};
		configErrors = {};
		onvaliditychange?.(true);
		emit(rules.filter((_, i) => i !== idx));
	}

	function updateRule(idx: number, patch: Partial<RuleItem>) {
		emit(rules.map((item, i) => (i === idx ? { ...item, ...patch } : item)));
	}

	function updateConfigJson(idx: number, raw: string) {
		configDrafts = { ...configDrafts, [idx]: raw };
		try {
			const parsed = JSON.parse(raw);
			if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
				const { [idx]: _, ...restErrors } = configErrors;
				configErrors = restErrors;
				onvaliditychange?.(Object.keys(restErrors).length === 0);
				updateRule(idx, { config: parsed as Record<string, unknown> });
				return;
			}
			configErrors = { ...configErrors, [idx]: 'Config must be a JSON object.' };
			onvaliditychange?.(false);
		} catch {
			configErrors = { ...configErrors, [idx]: 'Invalid JSON.' };
			onvaliditychange?.(false);
		}
	}
</script>

<div class="iikiti-rule-builder">
	{#if rules.length === 0}
		<p class="iikiti-rule-builder__empty">No rules configured yet.</p>
	{:else}
		{#each rules as item, idx (idx)}
			<div class="iikiti-rule-builder__row">
				<select
					aria-label="Rule type"
					value={item.rule}
					onchange={(e) => updateRule(idx, { rule: (e.currentTarget as HTMLSelectElement).value })}
				>
					{#each availableRules as meta (meta.name)}
						<option value={meta.name}>{meta.label}</option>
					{/each}
					{#if item.rule && !availableRules.some((meta) => meta.name === item.rule)}
						<option value={item.rule}>{item.rule}</option>
					{/if}
				</select>

				{#if showPriority}
					<input
						type="number"
						aria-label="Priority"
						style="width:84px;"
						value={item.priority ?? 0}
						onchange={(e) => updateRule(idx, { priority: Number((e.currentTarget as HTMLInputElement).value) || 0 })}
					/>
				{/if}

				<input
					type="text"
					aria-label="Rule config JSON"
					aria-invalid={Boolean(configErrors[idx])}
					style="flex:1;min-width:160px;font-family:monospace;"
					value={configDrafts[idx] ?? JSON.stringify(item.config ?? {})}
					oninput={(e) => updateConfigJson(idx, (e.currentTarget as HTMLInputElement).value)}
					placeholder={'{"type":"page"}'}
				/>
				{#if configErrors[idx]}
					<span style="color:#dc2626;font-size:0.75rem;">{configErrors[idx]}</span>
				{/if}

				<button type="button" class="iikiti-btn iikiti-btn--small iikiti-btn--danger" onclick={() => removeRule(idx)}>
					Remove
				</button>
			</div>
		{/each}
	{/if}

	<button type="button" class="iikiti-btn iikiti-btn--small" onclick={addRule}>
		+ Add Rule
	</button>
</div>

<style>
	.iikiti-rule-builder {
		display: flex;
		flex-direction: column;
		gap: 8px;
	}
	.iikiti-rule-builder__empty {
		margin: 0;
		font-size: 0.88rem;
		opacity: 0.75;
	}
	.iikiti-rule-builder__row {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
		align-items: center;
	}
</style>
