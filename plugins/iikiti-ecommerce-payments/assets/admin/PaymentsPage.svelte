<script lang="ts">
	let secretKey = $state('');
	let status = $state<string | null>(null);
</script>

<section class="ecommerce-payments-admin">
	<h1>Payment Gateways & Credentials</h1>
	<label>
		Write-Only Gateway Secret Key
		<input type="password" autocomplete="off" bind:value={secretKey} placeholder="sk_live_..." />
	</label>
	{#if status}<p role="status">{status}</p>{/if}
</section>
