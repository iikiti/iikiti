<script lang="ts">
	let orders = $state<Array<{ id: number; orderNumber: string; state: string; totalMinor: number; currencyCode: string }>>([]);
	let error = $state<string | null>(null);

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/orders', { credentials: 'same-origin' });
		if (res.ok) {
			orders = await res.json();
			error = null;
		} else {
			error = `Failed to load orders (HTTP ${res.status}).`;
		}
	}

	$effect(() => {
		void load();
	});
</script>

<section class="ecommerce-orders-admin">
	<h1>Orders, Refunds & RMAs</h1>
	{#if error}<p role="alert">{error}</p>{/if}
	<ul>
		{#each orders as o (o.id)}
			<li>{o.orderNumber} — {o.state} ({(o.totalMinor / 100).toFixed(2)} {o.currencyCode})</li>
		{/each}
	</ul>
</section>
