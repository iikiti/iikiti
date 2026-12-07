<script lang="ts">
	let baseCurrency = $state('USD');
	let priceListResolutionStrategy = $state<'lowest' | 'highest_priority'>('lowest');
	let allowCouponStackWithPriceLists = $state<boolean | null>(null);
	let saved = $state(false);

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/settings', { credentials: 'same-origin' });
		if (res.ok) {
			const data = await res.json();
			baseCurrency = data.baseCurrency ?? 'USD';
			priceListResolutionStrategy = data.priceListResolutionStrategy ?? 'lowest';
			allowCouponStackWithPriceLists = data.allowCouponStackWithPriceLists ?? null;
		}
	}

	async function save(): Promise<void> {
		const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
		const res = await fetch('/api/admin/ecommerce/settings', {
			method: 'PUT',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
			body: JSON.stringify({ baseCurrency, priceListResolutionStrategy, allowCouponStackWithPriceLists }),
		});
		saved = res.ok;
	}

	$effect(() => {
		void load();
	});
</script>

<section class="ecommerce-store-settings">
	<h1>Store Settings</h1>
	<label>Base Currency <input bind:value={baseCurrency} maxlength="3" /></label>
	<label>
		Price List Strategy
		<select bind:value={priceListResolutionStrategy}>
			<option value="lowest">Lowest Price Wins</option>
			<option value="highest_priority">Highest Priority Wins</option>
		</select>
	</label>
	<button type="button" onclick={save}>Save Settings</button>
	{#if saved}<p role="status">Saved.</p>{/if}
</section>
