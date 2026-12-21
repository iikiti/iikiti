<script lang="ts">
	type ApiClient = { token?: string | null; siteHost?: string | null };

	let { api }: { api?: ApiClient } = $props();

	let accountTypes = $state<Array<Record<string, unknown>>>([]);
	let name = $state('');
	let code = $state('');
	let segment = $state<'any' | 'b2c' | 'b2b'>('any');
	let defaultDiscountBps = $state(0);
	let allowCoupons = $state(true);
	let badgeLabel = $state('');
	let error = $state('');
	let notice = $state('');

	function authHeaders(json = false): Record<string, string> {
		const headers: Record<string, string> = {};
		if (json) headers['Content-Type'] = 'application/json';
		if (api?.token) headers['X-AUTH-TOKEN'] = api.token;
		if (api?.siteHost) headers['X-SITE-HOST'] = api.siteHost;
		if (json) {
			const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
			if (csrf) headers['X-CSRF-Token'] = csrf;
		}
		return headers;
	}

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/account-types', {
			credentials: 'same-origin',
			headers: authHeaders(false),
		});
		if (!res.ok) {
			error = 'Failed to load account types.';
			return;
		}
		const data = await res.json();
		accountTypes = Array.isArray(data) ? data : (Array.isArray(data.items) ? data.items : []);
	}

	async function createType(): Promise<void> {
		error = '';
		notice = '';
		const res = await fetch('/api/admin/ecommerce/account-types', {
			method: 'POST',
			credentials: 'same-origin',
			headers: authHeaders(true),
			body: JSON.stringify({
				name,
				code,
				segment,
				defaultDiscountBps: Number(defaultDiscountBps) || 0,
				allowCoupons,
				badgeLabel: badgeLabel || null,
			}),
		});
		if (!res.ok) {
			const payload = await res.json().catch(() => ({}));
			error = String(payload.error ?? 'Failed to create account type.');
			return;
		}
		name = '';
		code = '';
		defaultDiscountBps = 0;
		badgeLabel = '';
		notice = 'Account type created.';
		await load();
	}

	$effect(() => {
		void load();
	});
</script>

<section class="ecommerce-account-types">
	<h1>Account Types</h1>
	{#if error}<p role="alert">{error}</p>{/if}
	{#if notice}<p role="status">{notice}</p>{/if}

	<form onsubmit={(e) => { e.preventDefault(); void createType(); }}>
		<label>Name <input bind:value={name} required /></label>
		<label>Code <input bind:value={code} required /></label>
		<label>
			Segment
			<select bind:value={segment}>
				<option value="any">Any (B2C &amp; B2B)</option>
				<option value="b2c">B2C (Membership / VIP)</option>
				<option value="b2b">B2B (Wholesale)</option>
			</select>
		</label>
		<label>Default Discount (bps) <input type="number" min="0" max="10000" bind:value={defaultDiscountBps} /></label>
		<label>Badge Label <input bind:value={badgeLabel} maxlength="64" /></label>
		<label><input type="checkbox" bind:checked={allowCoupons} /> Allow Coupons</label>
		<button type="submit">Create Account Type</button>
	</form>

	<table>
		<thead>
			<tr><th>Name</th><th>Code</th><th>Segment</th><th>Discount</th><th>Coupons</th><th>Enabled</th></tr>
		</thead>
		<tbody>
			{#each accountTypes as at (at.id)}
				<tr>
					<td>{at.name}</td>
					<td>{at.code}</td>
					<td>{at.segment}</td>
					<td>{Number(at.defaultDiscountBps ?? 0) / 100}%</td>
					<td>{at.allowCoupons ? 'Yes' : 'No'}</td>
					<td>{at.enabled ? 'Yes' : 'No'}</td>
				</tr>
			{/each}
		</tbody>
	</table>
</section>
