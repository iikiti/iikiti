<script lang="ts">
	type Zone = { id: number; code: string; name: string; isFallback: boolean };
	let zones = $state<Zone[]>([]);

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/shipping-zones', { credentials: 'same-origin' });
		if (res.ok) {
			zones = await res.json();
		}
	}

	$effect(() => {
		void load();
	});
</script>

<section class="ecommerce-shipping-admin">
	<h1>Regional Shipping Zones & Methods</h1>
	<ul>
		{#each zones as z (z.id)}
			<li>{z.name} ({z.code}) {z.isFallback ? '— Fallback' : ''}</li>
		{/each}
	</ul>
</section>
