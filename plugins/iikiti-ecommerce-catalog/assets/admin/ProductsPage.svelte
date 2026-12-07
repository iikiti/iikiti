<script lang="ts">
	let items = $state<Array<{ id: number; slug: string; productKind: string }>>([]);

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/products', { credentials: 'same-origin' });
		if (res.ok) {
			items = await res.json();
		}
	}

	$effect(() => {
		void load();
	});
</script>

<section class="ecommerce-products-admin">
	<h1>Products & Variants</h1>
	<ul>
		{#each items as item (item.id)}
			<li>{item.slug} ({item.productKind})</li>
		{/each}
	</ul>
</section>
