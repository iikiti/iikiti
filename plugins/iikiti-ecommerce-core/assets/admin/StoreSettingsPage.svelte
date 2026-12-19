<script lang="ts">
	import StoreHoursEditor from './StoreHoursEditor.svelte';

	type ApiClient = { token?: string | null; siteHost?: string | null };

	let { api }: { api?: ApiClient } = $props();

	let baseCurrency = $state('USD');
	let priceListResolutionStrategy = $state<'lowest' | 'highest_priority'>('lowest');
	let allowCouponStackWithPriceLists = $state<boolean | null>(null);
	let storeTimezone = $state('UTC');
	let closedBehavior = $state('notice_only');
	let closedMessage = $state('');
	let weeklyHours = $state<Record<string, Array<{ open: string; close: string }>>>({});
	let closureRules = $state<Array<Record<string, unknown>>>([]);
	let holidays = $state<Array<Record<string, unknown>>>([]);
	let saved = $state(false);
	let error = $state('');

	function authHeaders(json = true): Record<string, string> {
		const headers: Record<string, string> = {};
		if (json) headers['Content-Type'] = 'application/json';
		if (api?.token) headers['X-AUTH-TOKEN'] = api.token;
		if (api?.siteHost) headers['X-SITE-HOST'] = api.siteHost;
		return headers;
	}

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/settings', {
			credentials: 'same-origin',
			headers: authHeaders(false),
		});
		if (!res.ok) return;
		const data = await res.json();
		baseCurrency = data.baseCurrency ?? 'USD';
		priceListResolutionStrategy = data.priceListResolutionStrategy ?? 'lowest';
		allowCouponStackWithPriceLists = data.allowCouponStackWithPriceLists ?? null;
		storeTimezone = data.storeTimezone ?? 'UTC';
		closedBehavior = data.closedBehavior ?? 'notice_only';
		closedMessage = data.closedMessage ?? '';
		if (data.storeHours) {
			weeklyHours = data.storeHours.weeklyHours ?? {};
			closureRules = data.storeHours.closureRules ?? [];
			holidays = data.storeHours.holidays ?? [];
		}
	}

	async function save(): Promise<void> {
		error = '';
		saved = false;
		const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
		const res = await fetch('/api/admin/ecommerce/settings', {
			method: 'PUT',
			credentials: 'same-origin',
			headers: { ...authHeaders(true), 'X-CSRF-Token': csrf },
			body: JSON.stringify({
				baseCurrency,
				priceListResolutionStrategy,
				allowCouponStackWithPriceLists,
				storeTimezone,
				closedBehavior,
				closedMessage: closedMessage || null,
				storeHours: {
					timezone: storeTimezone,
					weeklyHours,
					closureRules,
					holidays,
				},
			}),
		});
		if (!res.ok) {
			const body = await res.json().catch(() => ({}));
			error = body.error ?? 'Failed to save settings.';
			return;
		}
		saved = true;
	}

	$effect(() => {
		void load();
	});
</script>

<section class="ecommerce-store-settings">
	<h1>Store Settings &amp; Hours</h1>
	<label>Base Currency <input bind:value={baseCurrency} maxlength="3" /></label>
	<label>
		Price List Strategy
		<select bind:value={priceListResolutionStrategy}>
			<option value="lowest">Lowest Price Wins</option>
			<option value="highest_priority">Highest Priority Wins</option>
		</select>
	</label>

	<StoreHoursEditor
		{api}
		bind:timezone={storeTimezone}
		bind:closedBehavior
		bind:closedMessage
		bind:weeklyHours
		bind:closureRules
		bind:holidays
	/>

	<button type="button" onclick={save}>Save Settings</button>
	{#if error}<p role="alert">{error}</p>{/if}
	{#if saved}<p role="status">Saved.</p>{/if}
</section>
