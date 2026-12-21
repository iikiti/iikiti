<script lang="ts">
	type Operator = 'AND' | 'OR';
	type ConditionNode = {
		type: 'condition';
		field: string;
		operator: string;
		value: string | number | boolean | (string | number)[];
	};
	type GroupNode = {
		type: 'group';
		operator: Operator;
		children: (GroupNode | ConditionNode)[];
	};

	const MAX_DEPTH = 4;

	let {
		expression = $bindable<GroupNode>({
			type: 'group',
			operator: 'AND',
			children: [{ type: 'condition', field: 'email', operator: 'domain_equals', value: '@example.com' }],
		}),
	} = $props();

	let dryRunResult = $state<string | null>(null);

	function formatPreview(node: GroupNode | ConditionNode): string {
		if (node.type === 'condition') {
			return `${node.field} ${node.operator} ${JSON.stringify(node.value)}`;
		}
		return `(${node.children.map(formatPreview).join(` ${node.operator} `)})`;
	}

	function addCondition(group: GroupNode, field = 'email'): void {
		const defaultOp = field === 'account_type' ? 'equals' : 'equals';
		group.children = [...group.children, { type: 'condition', field, operator: defaultOp, value: field === 'account_type' ? 1 : '' }];
	}

	function addGroup(group: GroupNode, depth: number): void {
		if (depth >= MAX_DEPTH) return;
		group.children = [
			...group.children,
			{ type: 'group', operator: 'OR', children: [{ type: 'condition', field: 'user_group', operator: 'equals', value: 1 }] },
		];
	}

	async function runDryRun(): Promise<void> {
		const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
		const res = await fetch('/api/admin/ecommerce/coupons/dry-run', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
			body: JSON.stringify({ restrictionExpression: expression, context: { isAuthenticated: true } }),
		});
		const data = await res.json();
		dryRunResult = data.eligible ? 'Eligible' : (data.error ?? 'Not eligible');
	}
</script>

<div class="coupon-restriction-builder">
	<div class="builder-header">
		<label>
			Root Logic:
			<select bind:value={expression.operator}>
				<option value="AND">ALL (AND)</option>
				<option value="OR">ANY (OR)</option>
			</select>
		</label>
		<button type="button" onclick={() => addCondition(expression)}>+ Condition</button>
		<button type="button" onclick={() => addCondition(expression, 'account_type')}>+ Account Type</button>
		<button type="button" onclick={() => addGroup(expression, 1)}>+ Nested Group</button>
		<button type="button" onclick={runDryRun}>Test Expression</button>
	</div>

	<pre class="live-preview">{formatPreview(expression)}</pre>

	{#if dryRunResult !== null}
		<p class="dry-run-result">Dry-run result: {dryRunResult}</p>
	{/if}
</div>
