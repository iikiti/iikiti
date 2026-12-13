<script lang="ts">
	export let demand: Array<{ variant_id: number; waiting_count: number }> = [];
</script>

<section class="iikiti-admin-wishlists">
	<h1>Wishlists &amp; Back-in-Stock Alerts</h1>
	<p>Track restock demand and automated inventory restock notifications.</p>
	<ul>
		{#each demand as row}
			<li>Variant #{row.variant_id}: {row.waiting_count} waiting</li>
		{/each}
	</ul>
</section>
