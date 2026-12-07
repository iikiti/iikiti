<script lang="ts">
	type PriceList = { id: number; name: string; currencyCode: string; priority: number; enabled: boolean };
	let lists = $state<PriceList[]>([]);

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/price-lists', { credentials: 'same-origin' });
		if (res.ok) {
			lists = await res.json();
		}
	}

	$effect(() => {
		void load();
	});
</script>

<section class="ecommerce-price-lists-admin">
	<h1>Customer-Type Price Lists & Bulk Tiers</h1>
	<ul>
		{#each lists as pl (pl.id)}
			<li>{pl.name} ({pl.currencyCode}, priority {pl.priority})</li>
		{/each}
	</ul>
</section>
