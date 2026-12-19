<script lang="ts">
	import ConditionGroupEditor from './ConditionGroupEditor.svelte';
	import {
		MAX_CONDITION_DEPTH,
		countRules,
		createDefaultRule,
		createEmptyGroup,
		isConditionGroup,
		type ConditionGroupNode,
		type ConditionRuleNode,
		type ExportFieldMeta,
		type ExportOperatorMeta,
	} from '../../lib/exportClient';

	const MAX_TOTAL_RULES = 50;

	interface Props {
		group: ConditionGroupNode;
		fields: ExportFieldMeta[];
		depth?: number;
		totalRuleCount?: number;
		onchange: (next: ConditionGroupNode) => void;
		onremove?: () => void;
	}

	let { group, fields, depth = 1, totalRuleCount, onchange, onremove }: Props = $props();

	const effectiveRuleCount = $derived(totalRuleCount ?? countRules(group));

	const filterableFields = $derived(fields.filter((f) => f.filterable));

	function getFieldMeta(key: string): ExportFieldMeta | undefined {
		return filterableFields.find((f) => f.key === key) ?? filterableFields[0];
	}

	function getOperatorMeta(field: ExportFieldMeta | undefined, opValue: string): ExportOperatorMeta | undefined {
		return field?.operators.find((op) => op.value === opValue) ?? field?.operators[0];
	}

	function setCombinator(combinator: 'and' | 'or') {
		onchange({ ...group, combinator });
	}

	function addRule() {
		onchange({
			...group,
			items: [...group.items, createDefaultRule(filterableFields)],
		});
	}

	function addSubgroup() {
		if (depth >= MAX_CONDITION_DEPTH) return;
		onchange({
			...group,
			items: [...group.items, createEmptyGroup(group.combinator === 'and' ? 'or' : 'and')],
		});
	}

	function removeItem(index: number) {
		onchange({
			...group,
			items: group.items.filter((_, i) => i !== index),
		});
	}

	function updateItem(index: number, nextItem: ConditionRuleNode | ConditionGroupNode) {
		onchange({
			...group,
			items: group.items.map((item, i) => (i === index ? nextItem : item)),
		});
	}

	function updateRuleField(index: number, rule: ConditionRuleNode, fieldKey: string) {
		const nextField = getFieldMeta(fieldKey);
		const nextOp = nextField?.operators[0]?.value ?? 'eq';
		const nextValue =
			nextField?.type === 'bool'
				? true
				: nextField?.type === 'enum'
					? (nextField.enumValues[0] ?? '')
					: '';
		updateItem(index, { field: fieldKey, operator: nextOp, value: nextValue });
	}

	function updateRuleOperator(index: number, rule: ConditionRuleNode, opValue: string) {
		const field = getFieldMeta(rule.field);
		const op = getOperatorMeta(field, opValue);
		if (op?.unary) {
			updateItem(index, { field: rule.field, operator: opValue });
			return;
		}
		// Re-initialize typed defaults when switching back from a unary operator.
		const needsDefault = rule.value === undefined || rule.value === null || rule.value === '';
		const defaultVal =
			field?.type === 'bool'
				? true
				: field?.type === 'enum'
					? (field.enumValues[0] ?? '')
					: '';
		updateItem(index, {
			field: rule.field,
			operator: opValue,
			value: needsDefault ? defaultVal : rule.value,
		});
	}

	function updateRuleValue(index: number, rule: ConditionRuleNode, value: unknown) {
		updateItem(index, { ...rule, value });
	}
</script>

<div
	class="rounded border border-border bg-surface p-3 space-y-2"
	style={depth > 1 ? 'margin-left: 1rem; border-left: 3px solid var(--color-accent, #2563eb);' : ''}
	role="group"
	aria-label={`Condition group (level ${depth})`}
>
	<div class="flex flex-wrap items-center justify-between gap-2">
		<div class="flex items-center gap-2 text-xs">
			<span class="font-medium text-text-muted">Match</span>
			<select
				aria-label="Group combinator"
				class="rounded border border-border bg-surface px-2 py-1 text-xs font-medium"
				value={group.combinator}
				onchange={(e) => setCombinator((e.currentTarget as HTMLSelectElement).value === 'or' ? 'or' : 'and')}
			>
				<option value="and">ALL (AND)</option>
				<option value="or">ANY (OR)</option>
			</select>
			<span class="text-text-muted">of the following</span>
		</div>
		<div class="flex items-center gap-1.5">
			<button
				type="button"
				class="rounded border border-border bg-surface px-2 py-1 text-xs hover:bg-surface-hover disabled:opacity-50"
				onclick={addRule}
				disabled={filterableFields.length === 0 || effectiveRuleCount >= MAX_TOTAL_RULES}
				title={effectiveRuleCount >= MAX_TOTAL_RULES ? `Maximum of ${MAX_TOTAL_RULES} rules reached` : undefined}
			>
				+ Condition
			</button>
			{#if depth < MAX_CONDITION_DEPTH}
				<button
					type="button"
					class="rounded border border-border bg-surface px-2 py-1 text-xs hover:bg-surface-hover"
					onclick={addSubgroup}
				>
					+ Group
				</button>
			{/if}
			{#if onremove}
				<button
					type="button"
					class="rounded border border-red-300 px-2 py-1 text-xs text-red-700 hover:bg-red-50"
					onclick={onremove}
					aria-label="Remove condition group"
				>
					Remove Group
				</button>
			{/if}
		</div>
	</div>

	{#if group.items.length === 0}
		<p class="text-xs text-text-muted italic">No conditions in this group — all records will match.</p>
	{:else}
		<div class="space-y-2">
			{#each group.items as item, idx (idx)}
				{#if isConditionGroup(item)}
					<ConditionGroupEditor
						group={item}
						{fields}
						depth={depth + 1}
						totalRuleCount={effectiveRuleCount}
						onchange={(next) => updateItem(idx, next)}
						onremove={() => removeItem(idx)}
					/>
				{:else}
					{@const field = getFieldMeta(item.field)}
					{@const op = getOperatorMeta(field, item.operator)}
					<div class="flex flex-wrap items-center gap-2 rounded bg-surface-muted p-2">
						<select
							aria-label="Condition field"
							class="rounded border border-border bg-surface px-2 py-1 text-xs"
							value={item.field}
							onchange={(e) => updateRuleField(idx, item, (e.currentTarget as HTMLSelectElement).value)}
						>
							{#each filterableFields as f (f.key)}
								<option value={f.key}>{f.label} ({f.type})</option>
							{/each}
						</select>

						<select
							aria-label="Condition operator"
							class="rounded border border-border bg-surface px-2 py-1 text-xs"
							value={item.operator}
							onchange={(e) => updateRuleOperator(idx, item, (e.currentTarget as HTMLSelectElement).value)}
						>
							{#each field?.operators ?? [] as operatorOption (operatorOption.value)}
								<option value={operatorOption.value}>{operatorOption.label}</option>
							{/each}
						</select>

						{#if !op?.unary}
							{#if op?.multi}
								<input
									type="text"
									aria-label="Condition values (comma-separated)"
									class="min-w-[180px] flex-1 rounded border border-border bg-surface px-2 py-1 text-xs"
									placeholder="value1, value2, ..."
									value={Array.isArray(item.value) ? item.value.join(', ') : String(item.value ?? '')}
									oninput={(e) => updateRuleValue(idx, item, (e.currentTarget as HTMLInputElement).value)}
								/>
							{:else if field?.type === 'bool'}
								<select
									aria-label="Boolean value"
									class="rounded border border-border bg-surface px-2 py-1 text-xs"
									value={String(item.value ?? 'true')}
									onchange={(e) => updateRuleValue(idx, item, (e.currentTarget as HTMLSelectElement).value === 'true')}
								>
									<option value="true">True</option>
									<option value="false">False</option>
								</select>
							{:else if field?.type === 'enum' && field.enumValues.length > 0}
								<select
									aria-label="Enum value"
									class="rounded border border-border bg-surface px-2 py-1 text-xs"
									value={String(item.value ?? field.enumValues[0])}
									onchange={(e) => updateRuleValue(idx, item, (e.currentTarget as HTMLSelectElement).value)}
								>
									{#each field.enumValues as ev (ev)}
										<option value={ev}>{ev}</option>
									{/each}
								</select>
							{:else if field?.type === 'int' || field?.type === 'float'}
								<input
									type="number"
									step={field.type === 'float' ? 'any' : '1'}
									aria-label="Numeric value"
									class="min-w-[120px] flex-1 rounded border border-border bg-surface px-2 py-1 text-xs"
									value={String(item.value ?? '')}
									oninput={(e) => updateRuleValue(idx, item, (e.currentTarget as HTMLInputElement).value)}
								/>
							{:else if field?.type === 'datetime'}
								<input
									type="date"
									aria-label="Date value"
									class="rounded border border-border bg-surface px-2 py-1 text-xs"
									value={String(item.value ?? '').slice(0, 10)}
									oninput={(e) => updateRuleValue(idx, item, (e.currentTarget as HTMLInputElement).value)}
								/>
							{:else}
								<input
									type="text"
									aria-label="Condition value"
									class="min-w-[160px] flex-1 rounded border border-border bg-surface px-2 py-1 text-xs"
									placeholder="Enter value…"
									value={String(item.value ?? '')}
									oninput={(e) => updateRuleValue(idx, item, (e.currentTarget as HTMLInputElement).value)}
								/>
							{/if}
						{/if}

						<button
							type="button"
							class="rounded border border-red-300 px-2 py-1 text-xs text-red-700 hover:bg-red-50"
							onclick={() => removeItem(idx)}
							aria-label="Remove condition"
						>
							Remove
						</button>
					</div>
				{/if}
			{/each}
		</div>
	{/if}
</div>
