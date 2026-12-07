<script lang="ts">
	let items = $state<Array<{ id: number; title: string; slug: string }>>([]);

	async function load(): Promise<void> {
		const res = await fetch('/api/ecommerce/v1/products', { credentials: 'same-origin' });
		if (res.ok) {
			const data = await res.json();
			items = data.items ?? [];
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
			<li>{item.title} ({item.slug})</li>
		{/each}
	</ul>
</section>
