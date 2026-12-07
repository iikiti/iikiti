<script lang="ts">
	let warehouses = $state<Array<{ id: number; code: string; name: string; priority: number }>>([]);

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/warehouses', { credentials: 'same-origin' });
		if (res.ok) {
			warehouses = await res.json();
		}
	}

	$effect(() => {
		void load();
	});
</script>

<section class="ecommerce-inventory-admin">
	<h1>Warehouses & Stock Levels</h1>
	<ul>
		{#each warehouses as wh (wh.id)}
			<li>{wh.name} ({wh.code}, priority {wh.priority})</li>
		{/each}
	</ul>
</section>
