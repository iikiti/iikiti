<script lang="ts">
	let gatewayCode = $state('stripe');
	let secretType = $state<'api_secret' | 'webhook_secret'>('api_secret');
	let secretKey = $state('');
	let status = $state<string | null>(null);

	async function saveSecret(): Promise<void> {
		const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
		const res = await fetch(`/api/admin/ecommerce/payments/gateways/${encodeURIComponent(gatewayCode)}/secret`, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
			body: JSON.stringify({ secretType, secret: secretKey }),
		});
		if (res.ok) {
			secretKey = '';
			status = 'Secret saved.';
		} else {
			status = 'Failed to save secret.';
		}
	}
</script>

<section class="ecommerce-payments-admin">
	<h1>Payment Gateways & Credentials</h1>
	<label>Gateway Code <input bind:value={gatewayCode} /></label>
	<label>
		Secret Type
		<select bind:value={secretType}>
			<option value="api_secret">API Secret Key</option>
			<option value="webhook_secret">Webhook Signing Secret</option>
		</select>
	</label>
	<label>
		Write-Only Secret Value
		<input type="password" autocomplete="off" bind:value={secretKey} placeholder="sk_live_... or whsec_..." />
	</label>
	<button type="button" onclick={saveSecret}>Save Secret</button>
	{#if status}<p role="status">{status}</p>{/if}
</section>
