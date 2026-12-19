<script lang="ts">
	import { onMount } from 'svelte';

	type ApiClient = { token?: string | null; siteHost?: string | null };
	type Tab = 'pickups' | 'locations' | 'pos';
	type PickupRow = {
		id: number;
		orderNumber: string;
		businessLocationId: number;
		state: string;
		pickupWindowStart: string;
		pickupWindowEnd: string;
		pickupPersonName?: string | null;
	};
	type LocationRow = {
		businessLocationId: number;
		locationName: string;
		config: {
			warehouseId: number | null;
			pickupEnabled: boolean;
			posEnabled: boolean;
			prepLeadTimeMinutes: number;
			pickupSlotDurationMinutes: number;
			maxOrdersPerSlot: number | null;
			pickupHoldDays: number;
			pickupFeeMinor: number;
		};
	};

	let { api }: { api?: ApiClient } = $props();

	let activeTab = $state<Tab>('pickups');
	let pickups = $state<PickupRow[]>([]);
	let locations = $state<LocationRow[]>([]);
	let error = $state('');
	let status = $state('');
	let handoverCodes = $state<Record<number, string>>({});
	let overrideReasons = $state<Record<number, string>>({});

	function authHeaders(json = true): Record<string, string> {
		const headers: Record<string, string> = {};
		if (json) headers['Content-Type'] = 'application/json';
		if (api?.token) headers['X-AUTH-TOKEN'] = api.token;
		if (api?.siteHost) headers['X-SITE-HOST'] = api.siteHost;
		return headers;
	}

	async function loadPickups(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/bopis/pickups', {
			credentials: 'same-origin',
			headers: authHeaders(false),
		});
		if (!res.ok) return;
		const data = await res.json();
		pickups = data.pickups ?? [];
	}

	async function loadLocations(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/bopis/locations', {
			credentials: 'same-origin',
			headers: authHeaders(false),
		});
		if (!res.ok) return;
		const data = await res.json();
		locations = data.locations ?? [];
	}

	async function actionPickup(id: number, action: 'prepare' | 'ready' | 'cancel'): Promise<void> {
		error = '';
		status = '';
		const res = await fetch(`/api/admin/ecommerce/bopis/pickups/${id}/${action}`, {
			method: 'POST',
			credentials: 'same-origin',
			headers: authHeaders(true),
			body: JSON.stringify({}),
		});
		if (!res.ok) {
			const body = await res.json().catch(() => ({}));
			error = body.error ?? 'Action failed.';
			return;
		}
		status = `Pickup #${id} updated (${action}).`;
		await loadPickups();
	}

	async function handoverPickup(id: number, staffOverride = false): Promise<void> {
		error = '';
		status = '';
		const res = await fetch(`/api/admin/ecommerce/bopis/pickups/${id}/handover`, {
			method: 'POST',
			credentials: 'same-origin',
			headers: authHeaders(true),
			body: JSON.stringify({
				pickupCode: handoverCodes[id] ?? '',
				staffOverride,
				overrideReason: staffOverride ? (overrideReasons[id] ?? '') : undefined,
			}),
		});
		if (!res.ok) {
			const body = await res.json().catch(() => ({}));
			error = body.error ?? 'Invalid pickup code.';
			return;
		}
		status = `Pickup #${id} completed.`;
		await loadPickups();
	}

	async function saveLocation(loc: LocationRow): Promise<void> {
		error = '';
		status = '';
		const res = await fetch(`/api/admin/ecommerce/bopis/locations/${loc.businessLocationId}`, {
			method: 'PUT',
			credentials: 'same-origin',
			headers: authHeaders(true),
			body: JSON.stringify(loc.config),
		});
		if (!res.ok) {
			const body = await res.json().catch(() => ({}));
			error = body.error ?? 'Failed to save location config.';
			return;
		}
		status = `Saved BOPIS config for ${loc.locationName}.`;
		await loadLocations();
	}

	onMount(() => {
		const params = new URLSearchParams(window.location.hash.split('?')[1] ?? window.location.search);
		const tab = params.get('tab');
		if (tab === 'pickups' || tab === 'locations' || tab === 'pos') {
			activeTab = tab;
		}
		void loadPickups();
		void loadLocations();
	});
</script>

<section class="iikiti-bopis-admin" aria-label="BOPIS & Point of Sale">
	<nav aria-label="BOPIS sections">
		<button type="button" onclick={() => (activeTab = 'pickups')} aria-pressed={activeTab === 'pickups'}>Pickup Queue</button>
		<button type="button" onclick={() => (activeTab = 'locations')} aria-pressed={activeTab === 'locations'}>Locations &amp; Rules</button>
		<button type="button" onclick={() => (activeTab = 'pos')} aria-pressed={activeTab === 'pos'}>Tablet POS</button>
	</nav>

	{#if error}<p role="alert">{error}</p>{/if}
	{#if status}<p role="status">{status}</p>{/if}

	{#if activeTab === 'pickups'}
		<table>
			<thead>
				<tr>
					<th>Order</th>
					<th>Status</th>
					<th>Pickup Window</th>
					<th>Actions</th>
				</tr>
			</thead>
			<tbody>
				{#each pickups as pickup}
					<tr>
						<td>{pickup.orderNumber}</td>
						<td>{pickup.state}</td>
						<td>{pickup.pickupWindowStart} &ndash; {pickup.pickupWindowEnd}</td>
						<td>
							{#if pickup.state === 'pending'}
								<button type="button" onclick={() => actionPickup(pickup.id, 'prepare')}>Prepare</button>
								<button type="button" onclick={() => actionPickup(pickup.id, 'ready')}>Mark Ready</button>
								<button type="button" onclick={() => actionPickup(pickup.id, 'cancel')}>Cancel</button>
							{:else if pickup.state === 'preparing'}
								<button type="button" onclick={() => actionPickup(pickup.id, 'ready')}>Mark Ready</button>
								<button type="button" onclick={() => actionPickup(pickup.id, 'cancel')}>Cancel</button>
							{:else if pickup.state === 'ready_for_pickup'}
								<input type="text" placeholder="Pickup code" bind:value={handoverCodes[pickup.id]} maxlength="12" />
								<button type="button" onclick={() => handoverPickup(pickup.id, false)}>Complete Handover</button>
								<input type="text" placeholder="Override reason" bind:value={overrideReasons[pickup.id]} maxlength="200" />
								<button type="button" onclick={() => handoverPickup(pickup.id, true)}>Override</button>
								<button type="button" onclick={() => actionPickup(pickup.id, 'cancel')}>Cancel</button>
							{/if}
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{:else if activeTab === 'locations'}
		<table>
			<thead>
				<tr>
					<th>Location</th>
					<th>Warehouse ID</th>
					<th>Pickup</th>
					<th>POS</th>
					<th>Lead (min)</th>
					<th>Slot (min)</th>
					<th>Max/Slot</th>
					<th>Hold (days)</th>
					<th>Fee (minor)</th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				{#each locations as loc}
					<tr>
						<td>{loc.locationName}</td>
						<td><input type="number" bind:value={loc.config.warehouseId} style="width: 5rem;" /></td>
						<td><input type="checkbox" bind:checked={loc.config.pickupEnabled} /></td>
						<td><input type="checkbox" bind:checked={loc.config.posEnabled} /></td>
						<td><input type="number" bind:value={loc.config.prepLeadTimeMinutes} style="width: 5rem;" /></td>
						<td><input type="number" bind:value={loc.config.pickupSlotDurationMinutes} style="width: 5rem;" /></td>
						<td><input type="number" bind:value={loc.config.maxOrdersPerSlot} style="width: 5rem;" /></td>
						<td><input type="number" bind:value={loc.config.pickupHoldDays} style="width: 4rem;" /></td>
						<td><input type="number" bind:value={loc.config.pickupFeeMinor} style="width: 5rem;" /></td>
						<td><button type="button" onclick={() => saveLocation(loc)}>Save</button></td>
					</tr>
				{/each}
			</tbody>
		</table>
	{:else}
		<p>Launch the touch-optimized <a href="#/ecommerce/pos">Tablet POS workspace</a> to process Stripe Terminal, Square Terminal, and Cash sales.</p>
	{/if}
</section>
