<script lang="ts">
	let plans = $state<Array<{ id: number; intervalUnit: string; intervalCount: number; priceMinor: number; currencyCode: string }>>([]);
	let error = $state<string | null>(null);

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/subscriptions/plans', { credentials: 'same-origin' });
		if (res.ok) {
			plans = await res.json();
			error = null;
		} else {
			error = `Failed to load subscription plans (HTTP ${res.status}).`;
		}
	}

	$effect(() => {
		void load();
	});
</script>

<section class="ecommerce-subscriptions-admin">
	<h1>Subscriptions</h1>
	{#if error}<p role="alert">{error}</p>{/if}
	<ul>
		{#each plans as p (p.id)}
			<li>Plan #{p.id} — {(p.priceMinor / 100).toFixed(2)} {p.currencyCode} / {p.intervalCount} {p.intervalUnit}</li>
		{/each}
	</ul>
</section>
