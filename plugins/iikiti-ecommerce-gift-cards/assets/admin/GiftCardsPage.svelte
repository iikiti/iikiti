<script lang="ts">
	export let giftCards: Array<{ id: number; codeLast4: string; balanceMinor: number; currencyCode: string; status: string }> = [];
</script>

<section class="iikiti-admin-gift-cards">
	<h1>Gift Cards &amp; Store Credit</h1>
	<p>Issue gift cards, inspect ledger-backed balances, and manage store credit accounts.</p>
	<ul>
		{#each giftCards as card}
			<li>•••• {card.codeLast4} — {card.balanceMinor} {card.currencyCode} ({card.status})</li>
		{/each}
	</ul>
</section>
