<script lang="ts">
	import { onMount } from 'svelte';

	type ApiError = Error & { status?: number; body?: { error?: string } };
	type ApiClient = {
		get: (path: string) => Promise<unknown>;
		post: (path: string, body?: unknown) => Promise<unknown>;
		patch: (path: string, body?: unknown) => Promise<unknown>;
		delete: (path: string) => Promise<unknown>;
	};
	type Tab = 'bundles' | 'rules';

	type BundleRow = {
		id: number;
		productId: number;
		variantId: number;
		bundleType: string;
		pricingMode: string;
		discountBps: number;
		discountMinor: number;
		enabled: boolean;
		availableQuantity: number;
	};

	type RuleRow = {
		id: number;
		name: string;
		placement: string;
		offerType: string;
		priority: number;
		targetVariantIds: number[];
		discountBps: number;
		maxRecommendations: number;
		headline: string;
		ctaLabel: string;
		enabled: boolean;
	};

	let { api }: { api?: ApiClient } = $props();

	let activeTab = $state<Tab>('bundles');
	let bundles = $state<BundleRow[]>([]);
	let rules = $state<RuleRow[]>([]);
	let error = $state('');
	let status = $state('');
	let busy = $state(false);
	let busyBundleId = $state<number | null>(null);
	let busyRuleId = $state<number | null>(null);

	let newRuleName = $state('');
	let newRulePlacement = $state('cart');
	let newRuleOfferType = $state('cross_sell');
	let newRuleTargets = $state('');
	let newRuleDiscountBps = $state(0);
	let newRuleHeadline = $state('');

	function extractError(err: unknown, fallback: string): string {
		const apiErr = err as ApiError | undefined;
		if (apiErr?.body?.error && typeof apiErr.body.error === 'string') {
			return apiErr.body.error;
		}
		if (err instanceof Error && err.message) {
			return err.message;
		}
		return fallback;
	}

	async function loadBundles(): Promise<void> {
		if (!api) return;
		try {
			const data = (await api.get('/admin/ecommerce/bundles')) as { bundles?: BundleRow[] } | null;
			bundles = data?.bundles ?? [];
		} catch (err) {
			error = extractError(err, 'Failed to load product bundles.');
		}
	}

	async function loadRules(): Promise<void> {
		if (!api) return;
		try {
			const data = (await api.get('/admin/ecommerce/merchandising-rules')) as { rules?: RuleRow[] } | null;
			rules = data?.rules ?? [];
		} catch (err) {
			error = extractError(err, 'Failed to load merchandising rules.');
		}
	}

	async function toggleBundle(bundle: BundleRow): Promise<void> {
		if (!api || busyBundleId === bundle.id) return;
		error = '';
		status = '';
		busyBundleId = bundle.id;
		try {
			await api.patch(`/admin/ecommerce/bundles/${bundle.id}`, { enabled: !bundle.enabled });
			status = `Bundle #${bundle.id} ${bundle.enabled ? 'disabled' : 'enabled'}.`;
			await loadBundles();
		} catch (err) {
			error = extractError(err, 'Could not update bundle status.');
		} finally {
			busyBundleId = null;
		}
	}

	async function deleteBundle(bundle: BundleRow): Promise<void> {
		if (!api || busyBundleId === bundle.id) return;
		if (!window.confirm(`Delete bundle #${bundle.id}? This cannot be undone.`)) {
			return;
		}
		error = '';
		status = '';
		busyBundleId = bundle.id;
		try {
			await api.delete(`/admin/ecommerce/bundles/${bundle.id}`);
			status = `Deleted bundle #${bundle.id}.`;
			await loadBundles();
		} catch (err) {
			error = extractError(err, 'Could not delete bundle.');
		} finally {
			busyBundleId = null;
		}
	}

	async function createRule(event: SubmitEvent): Promise<void> {
		event.preventDefault();
		if (!api || busy) return;
		error = '';
		status = '';

		const rawParts = newRuleTargets
			.split(',')
			.map((s) => s.trim())
			.filter((s) => s.length > 0);
		if (rawParts.length === 0) {
			error = 'Please enter at least one positive integer target variant ID.';
			return;
		}
		const targetVariantIds: number[] = [];
		for (const part of rawParts) {
			if (!/^\d+$/.test(part)) {
				error = `Invalid target variant ID "${part}". Enter positive integers separated by commas.`;
				return;
			}
			const parsed = Number(part);
			if (!Number.isSafeInteger(parsed) || parsed <= 0) {
				error = `Target variant ID "${part}" must be a positive integer.`;
				return;
			}
			if (!targetVariantIds.includes(parsed)) {
				targetVariantIds.push(parsed);
			}
		}

		busy = true;
		try {
			await api.post('/admin/ecommerce/merchandising-rules', {
				name: newRuleName.trim(),
				placement: newRulePlacement,
				offerType: newRuleOfferType,
				targetVariantIds,
				discountBps: Math.max(0, Math.min(10000, Number(newRuleDiscountBps) || 0)),
				headline: newRuleHeadline.trim(),
				enabled: true,
			});
			newRuleName = '';
			newRuleTargets = '';
			newRuleDiscountBps = 0;
			newRuleHeadline = '';
			status = 'Created merchandising rule.';
			await loadRules();
		} catch (err) {
			error = extractError(err, 'Could not create merchandising rule.');
		} finally {
			busy = false;
		}
	}

	async function toggleRule(rule: RuleRow): Promise<void> {
		if (!api || busyRuleId === rule.id) return;
		error = '';
		status = '';
		busyRuleId = rule.id;
		try {
			await api.patch(`/admin/ecommerce/merchandising-rules/${rule.id}`, { enabled: !rule.enabled });
			status = `Rule "${rule.name}" ${rule.enabled ? 'disabled' : 'enabled'}.`;
			await loadRules();
		} catch (err) {
			error = extractError(err, 'Could not update rule status.');
		} finally {
			busyRuleId = null;
		}
	}

	async function deleteRule(rule: RuleRow): Promise<void> {
		if (!api || busyRuleId === rule.id) return;
		if (!window.confirm(`Delete merchandising rule "${rule.name}"? This cannot be undone.`)) {
			return;
		}
		error = '';
		status = '';
		busyRuleId = rule.id;
		try {
			await api.delete(`/admin/ecommerce/merchandising-rules/${rule.id}`);
			status = `Deleted rule "${rule.name}".`;
			await loadRules();
		} catch (err) {
			error = extractError(err, 'Could not delete rule.');
		} finally {
			busyRuleId = null;
		}
	}

	onMount(() => {
		void loadBundles();
		void loadRules();
	});
</script>

<div class="ecom-bundles-admin">
	<header class="ecom-bundles-admin__header">
		<h1>Product Bundles &amp; Upsells</h1>
		<div class="ecom-bundles-admin__tabs" role="tablist" aria-label="Bundles and upsells sections">
			<button
				type="button"
				role="tab"
				id="tab-bundles"
				aria-selected={activeTab === 'bundles'}
				aria-controls="panel-bundles"
				class:active={activeTab === 'bundles'}
				onclick={() => (activeTab = 'bundles')}
			>
				Bundles ({bundles.length})
			</button>
			<button
				type="button"
				role="tab"
				id="tab-rules"
				aria-selected={activeTab === 'rules'}
				aria-controls="panel-rules"
				class:active={activeTab === 'rules'}
				onclick={() => (activeTab = 'rules')}
			>
				Cross-Sell &amp; Upsell Rules ({rules.length})
			</button>
		</div>
	</header>

	{#if error}
		<p class="ecom-bundles-admin__error" role="alert">{error}</p>
	{/if}
	{#if status}
		<p class="ecom-bundles-admin__status" role="status" aria-live="polite">{status}</p>
	{/if}

	{#if activeTab === 'bundles'}
		<section class="ecom-bundles-admin__panel" id="panel-bundles" role="tabpanel" aria-labelledby="tab-bundles">
			{#if bundles.length === 0}
				<p>No product bundles configured yet. Use the Bundles Admin API to attach components to a <code>KIND_BUNDLE</code> product variant.</p>
			{:else}
				<table>
					<thead>
						<tr>
							<th scope="col">ID</th>
							<th scope="col">Product / Variant</th>
							<th scope="col">Type</th>
							<th scope="col">Pricing</th>
							<th scope="col">Discount</th>
							<th scope="col">Virtual Stock</th>
							<th scope="col">Status</th>
							<th scope="col">Actions</th>
						</tr>
					</thead>
					<tbody>
						{#each bundles as bundle (bundle.id)}
							<tr>
								<td>#{bundle.id}</td>
								<td>P#{bundle.productId} / V#{bundle.variantId}</td>
								<td>{bundle.bundleType}</td>
								<td>{bundle.pricingMode}</td>
								<td>
									{#if bundle.discountBps > 0}
										{(bundle.discountBps / 100).toFixed(2)}%
									{:else if bundle.discountMinor > 0}
										{bundle.discountMinor} minor
									{:else}
										—
									{/if}
								</td>
								<td>{bundle.availableQuantity}</td>
								<td>{bundle.enabled ? 'Enabled' : 'Disabled'}</td>
								<td>
									<button
										type="button"
										disabled={busyBundleId === bundle.id}
										aria-label={`${bundle.enabled ? 'Disable' : 'Enable'} bundle #${bundle.id}`}
										onclick={() => toggleBundle(bundle)}
									>
										{bundle.enabled ? 'Disable' : 'Enable'}
									</button>
									<button
										type="button"
										disabled={busyBundleId === bundle.id}
										aria-label={`Delete bundle #${bundle.id}`}
										onclick={() => deleteBundle(bundle)}
									>
										Delete
									</button>
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			{/if}
		</section>
	{:else}
		<section class="ecom-bundles-admin__panel" id="panel-rules" role="tabpanel" aria-labelledby="tab-rules">
			<form class="ecom-bundles-admin__form" onsubmit={createRule}>
				<h2>New Merchandising Rule</h2>
				<div class="ecom-bundles-admin__grid">
					<label for="rule-name">
						Name
						<input id="rule-name" type="text" required bind:value={newRuleName} placeholder="Cart accessories upsell" />
					</label>
					<label for="rule-placement">
						Placement
						<select id="rule-placement" bind:value={newRulePlacement}>
							<option value="cart">Cart</option>
							<option value="checkout">Checkout</option>
							<option value="post_purchase">Post-Purchase</option>
						</select>
					</label>
					<label for="rule-offer-type">
						Offer Type
						<select id="rule-offer-type" bind:value={newRuleOfferType}>
							<option value="cross_sell">Cross-Sell</option>
							<option value="upsell">Upsell</option>
						</select>
					</label>
					<label for="rule-targets">
						Target Variant IDs (comma-separated)
						<input id="rule-targets" type="text" required bind:value={newRuleTargets} placeholder="12, 34" />
					</label>
					<label for="rule-discount-bps">
						Discount (bps, 100 = 1%)
						<input id="rule-discount-bps" type="number" min="0" max="10000" bind:value={newRuleDiscountBps} />
					</label>
					<label for="rule-headline">
						Headline
						<input id="rule-headline" type="text" bind:value={newRuleHeadline} placeholder="Complete your setup" />
					</label>
				</div>
				<button type="submit" disabled={busy}>{busy ? 'Creating…' : 'Create Rule'}</button>
			</form>

			{#if rules.length > 0}
				<table>
					<thead>
						<tr>
							<th scope="col">Name</th>
							<th scope="col">Placement</th>
							<th scope="col">Type</th>
							<th scope="col">Targets</th>
							<th scope="col">Discount</th>
							<th scope="col">Status</th>
							<th scope="col">Actions</th>
						</tr>
					</thead>
					<tbody>
						{#each rules as rule (rule.id)}
							<tr>
								<td>{rule.name}</td>
								<td>{rule.placement}</td>
								<td>{rule.offerType}</td>
								<td>{rule.targetVariantIds.join(', ')}</td>
								<td>{(rule.discountBps / 100).toFixed(2)}%</td>
								<td>{rule.enabled ? 'Enabled' : 'Disabled'}</td>
								<td>
									<button
										type="button"
										disabled={busyRuleId === rule.id}
										aria-label={`${rule.enabled ? 'Disable' : 'Enable'} rule ${rule.name}`}
										onclick={() => toggleRule(rule)}
									>
										{rule.enabled ? 'Disable' : 'Enable'}
									</button>
									<button
										type="button"
										disabled={busyRuleId === rule.id}
										aria-label={`Delete rule ${rule.name}`}
										onclick={() => deleteRule(rule)}
									>
										Delete
									</button>
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			{/if}
		</section>
	{/if}
</div>

<style>
	.ecom-bundles-admin { display: grid; gap: 1rem; padding: 1rem; }
	.ecom-bundles-admin__header { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.75rem; }
	.ecom-bundles-admin__tabs { display: flex; gap: 0.5rem; }
	.ecom-bundles-admin__tabs button.active { font-weight: 700; text-decoration: underline; }
	.ecom-bundles-admin__error { color: #b91c1c; }
	.ecom-bundles-admin__status { color: #166534; }
	.ecom-bundles-admin__grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 0.75rem; margin-bottom: 0.75rem; }
	.ecom-bundles-admin__form label { display: grid; gap: 0.25rem; font-size: 0.875rem; }
	table { width: 100%; border-collapse: collapse; margin-top: 1rem; }
	th, td { border-bottom: 1px solid #e5e7eb; padding: 0.5rem; text-align: left; }
</style>
