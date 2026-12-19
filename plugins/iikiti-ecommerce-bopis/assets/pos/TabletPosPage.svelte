<script lang="ts">
	import { onDestroy, onMount } from 'svelte';

	type ApiClient = { token?: string | null; siteHost?: string | null };
	type CatalogItem = {
		variant_id: number;
		sku: string;
		title: string;
		price_minor: number;
		currency_code: string;
		available: number;
	};
	type CartLine = {
		variantId: number;
		sku: string;
		title: string;
		unitPriceMinor: number;
		quantity: number;
	};
	type TerminalRow = { id: number; name: string; driverCode: string; businessLocationId: number; warehouseId: number };
	type SessionRow = { id: number; businessLocationId: number; warehouseId: number; terminalId: number | null; status: string; expectedCashMinor: number };

	let { api }: { api?: ApiClient } = $props();

	let terminals = $state<TerminalRow[]>([]);
	let sessions = $state<SessionRow[]>([]);
	let selectedSessionId = $state(0);
	let selectedTerminalId = $state(0);
	let openingCashMinor = $state(0);
	let countedCashMinor = $state(0);

	let searchQuery = $state('');
	let catalog = $state<CatalogItem[]>([]);
	let cart = $state<CartLine[]>([]);
	let cashTendered = $state('');
	let customerEmail = $state('');
	let statusMessage = $state('');
	let activeCheckoutId = $state<number | null>(null);
	let pollTimer: number | undefined;

	let activeSession = $derived(sessions.find((s) => s.id === selectedSessionId) ?? null);
	let activeWarehouseId = $derived(activeSession?.warehouseId ?? 0);
	let totalMinor = $derived(cart.reduce((sum, line) => sum + line.unitPriceMinor * line.quantity, 0));

	function authHeaders(json = true): Record<string, string> {
		const headers: Record<string, string> = {};
		if (json) headers['Content-Type'] = 'application/json';
		if (api?.token) headers['X-AUTH-TOKEN'] = api.token;
		if (api?.siteHost) headers['X-SITE-HOST'] = api.siteHost;
		return headers;
	}

	async function loadState(): Promise<void> {
		const [tRes, sRes] = await Promise.all([
			fetch('/api/admin/ecommerce/pos/terminals', { credentials: 'same-origin', headers: authHeaders(false) }),
			fetch('/api/admin/ecommerce/pos/sessions', { credentials: 'same-origin', headers: authHeaders(false) }),
		]);
		if (tRes.ok) {
			const data = await tRes.json();
			terminals = data.terminals ?? [];
			if (!selectedTerminalId && terminals.length > 0) selectedTerminalId = terminals[0].id;
		}
		if (sRes.ok) {
			const data = await sRes.json();
			sessions = (data.sessions ?? []).filter((s: SessionRow) => s.status === 'open');
			if (!selectedSessionId && sessions.length > 0) selectedSessionId = sessions[0].id;
		}
	}

	async function openShift(): Promise<void> {
		const terminal = terminals.find((t) => t.id === selectedTerminalId);
		if (!terminal) return;
		const res = await fetch('/api/admin/ecommerce/pos/sessions', {
			method: 'POST',
			credentials: 'same-origin',
			headers: authHeaders(true),
			body: JSON.stringify({
				businessLocationId: terminal.businessLocationId,
				warehouseId: terminal.warehouseId,
				terminalId: terminal.id,
				openingCashMinor,
			}),
		});
		if (res.ok) {
			const session = await res.json();
			await loadState();
			selectedSessionId = session.id;
			statusMessage = `Opened shift #${session.id}.`;
		}
	}

	async function closeShift(): Promise<void> {
		if (!selectedSessionId) return;
		const res = await fetch(`/api/admin/ecommerce/pos/sessions/${selectedSessionId}/close`, {
			method: 'POST',
			credentials: 'same-origin',
			headers: authHeaders(true),
			body: JSON.stringify({ countedCashMinor }),
		});
		if (res.ok) {
			statusMessage = `Closed shift #${selectedSessionId}.`;
			selectedSessionId = 0;
			await loadState();
		}
	}

	async function searchCatalog(): Promise<void> {
		if (!activeWarehouseId) return;
		const res = await fetch(`/api/admin/ecommerce/pos/catalog?warehouseId=${activeWarehouseId}&q=${encodeURIComponent(searchQuery)}`, {
			credentials: 'same-origin',
			headers: authHeaders(false),
		});
		if (!res.ok) return;
		const data = await res.json();
		catalog = data.items ?? [];
	}

	function addToCart(item: CatalogItem): void {
		const existing = cart.find((c) => c.variantId === item.variant_id);
		if (existing) {
			cart = cart.map((c) => (c.variantId === item.variant_id ? { ...c, quantity: c.quantity + 1 } : c));
		} else {
			cart = [
				...cart,
				{ variantId: item.variant_id, sku: item.sku, title: item.title, unitPriceMinor: item.price_minor, quantity: 1 },
			];
		}
	}

	function updateQty(variantId: number, delta: number): void {
		cart = cart
			.map((c) => (c.variantId === variantId ? { ...c, quantity: c.quantity + delta } : c))
			.filter((c) => c.quantity > 0);
	}

	function stopPolling(): void {
		if (pollTimer !== undefined) {
			window.clearInterval(pollTimer);
			pollTimer = undefined;
		}
	}

	function startPolling(checkoutId: number): void {
		stopPolling();
		pollTimer = window.setInterval(async () => {
			const res = await fetch(`/api/admin/ecommerce/pos/checkout/${checkoutId}/status`, {
				credentials: 'same-origin',
				headers: authHeaders(false),
			});
			if (!res.ok) return;
			const body = await res.json();
			statusMessage = `Checkout ${body.state}`;
			if (body.state === 'succeeded' || body.state === 'failed' || body.state === 'cancelled') {
				stopPolling();
				activeCheckoutId = null;
				if (body.state === 'succeeded') {
					cart = [];
					cashTendered = '';
				}
			}
		}, 2000);
	}

	async function submitCheckout(isCash: boolean): Promise<void> {
		if (!cart.length || !selectedSessionId || !selectedTerminalId) return;
		statusMessage = 'Starting payment...';
		const idempotencyKey = `pos_${selectedSessionId}_${Date.now()}`;
		const res = await fetch('/api/admin/ecommerce/pos/checkout', {
			method: 'POST',
			credentials: 'same-origin',
			headers: authHeaders(true),
			body: JSON.stringify({
				sessionId: selectedSessionId,
				terminalId: selectedTerminalId,
				idempotencyKey,
				items: cart.map((c) => ({ variantId: c.variantId, quantity: c.quantity })),
				customerEmail: customerEmail || undefined,
				cashTenderedMinor: isCash && cashTendered ? Math.round(Number(cashTendered) * 100) : undefined,
			}),
		});
		const body = await res.json().catch(() => ({}));
		if (!res.ok) {
			statusMessage = body.error ?? 'Checkout failed.';
			return;
		}
		activeCheckoutId = body.id ?? null;
		statusMessage = `Checkout ${body.state}${body.cashChangeMinor ? ` — Change: ${(body.cashChangeMinor / 100).toFixed(2)}` : ''}`;
		if (body.state === 'succeeded') {
			cart = [];
			cashTendered = '';
			activeCheckoutId = null;
		} else if (activeCheckoutId && (body.state === 'in_progress' || body.state === 'pending')) {
			startPolling(activeCheckoutId);
		}
	}

	async function cancelActive(): Promise<void> {
		if (!activeCheckoutId) return;
		stopPolling();
		await fetch(`/api/admin/ecommerce/pos/checkout/${activeCheckoutId}/cancel`, {
			method: 'POST',
			credentials: 'same-origin',
			headers: authHeaders(true),
		});
		statusMessage = 'Checkout cancelled.';
		activeCheckoutId = null;
	}

	onMount(() => {
		void loadState();
	});

	onDestroy(() => {
		stopPolling();
	});
</script>

<div class="iikiti-tablet-pos" style="display: grid; grid-template-columns: 1.4fr 1fr; gap: 1rem;">
	<section aria-label="POS Product Catalog">
		<div style="display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.75rem;">
			<select bind:value={selectedTerminalId} aria-label="Terminal">
				{#each terminals as t}
					<option value={t.id}>{t.name} ({t.driverCode})</option>
				{/each}
			</select>
			<select bind:value={selectedSessionId} aria-label="Open Session">
				<option value={0}>No shift selected</option>
				{#each sessions as s}
					<option value={s.id}>Shift #{s.id} (Loc {s.businessLocationId})</option>
				{/each}
			</select>
			<input type="number" bind:value={openingCashMinor} placeholder="Open cash (minor)" style="width: 8rem;" />
			<button type="button" onclick={openShift} disabled={!selectedTerminalId}>Open Shift</button>
			{#if selectedSessionId}
				<input type="number" bind:value={countedCashMinor} placeholder="Counted (minor)" style="width: 8rem;" />
				<button type="button" onclick={closeShift}>Close Shift</button>
			{/if}
		</div>

		<div style="display: flex; gap: 0.5rem;">
			<input type="search" bind:value={searchQuery} placeholder="Scan barcode or search SKU..." />
			<button type="button" onclick={searchCatalog} disabled={!activeWarehouseId}>Search</button>
		</div>
		<div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 0.5rem; margin-top: 0.75rem;">
			{#each catalog as item}
				<button type="button" onclick={() => addToCart(item)} disabled={item.available < 1}>
					<strong>{item.title}</strong><br />
					<small>{item.sku} &middot; {item.available} in stock</small><br />
					<span>{(item.price_minor / 100).toFixed(2)} {item.currency_code}</span>
				</button>
			{/each}
		</div>
	</section>

	<aside aria-label="POS Cart">
		<h3>Current Sale</h3>
		<ul>
			{#each cart as line}
				<li>
					{line.quantity}x {line.title} — {((line.unitPriceMinor * line.quantity) / 100).toFixed(2)}
					<button type="button" onclick={() => updateQty(line.variantId, -1)} aria-label="Decrease quantity">-</button>
					<button type="button" onclick={() => updateQty(line.variantId, 1)} aria-label="Increase quantity">+</button>
					<button type="button" onclick={() => updateQty(line.variantId, -line.quantity)} aria-label="Remove item">Remove</button>
				</li>
			{/each}
		</ul>
		<p><strong>Subtotal: {(totalMinor / 100).toFixed(2)}</strong></p>
		<label>
			Receipt Email (optional)
			<input type="email" bind:value={customerEmail} placeholder="customer@example.com" />
		</label>
		<label>
			Cash Tendered
			<input type="number" step="0.01" bind:value={cashTendered} placeholder="0.00" />
		</label>
		<div style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
			<button type="button" onclick={() => submitCheckout(false)} disabled={!cart.length || !selectedSessionId}>Charge Terminal</button>
			<button type="button" onclick={() => submitCheckout(true)} disabled={!cart.length || !selectedSessionId}>Complete Cash</button>
			{#if activeCheckoutId}
				<button type="button" onclick={cancelActive}>Cancel</button>
			{/if}
		</div>
		{#if statusMessage}
			<p role="status">{statusMessage}</p>
		{/if}
	</aside>
</div>
