<script lang="ts">
	interface ApiClient {
		getToken?: () => string | null;
		getSiteHost?: () => string | null;
	}

	let { api }: { api?: ApiClient } = $props();
	let orders = $state<Array<{ id: number; orderNumber: string; state: string; totalMinor: number; currencyCode: string }>>([]);
	let exporting = $state<string | null>(null);
	let error = $state<string | null>(null);

	function authHeaders(extra: Record<string, string> = {}): Record<string, string> {
		const headers: Record<string, string> = { ...extra };
		const token = api?.getToken?.();
		if (token) headers['X-AUTH-TOKEN'] = token;
		const siteHost = api?.getSiteHost?.();
		if (siteHost) headers['X-SITE-HOST'] = siteHost;
		return headers;
	}

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/orders', {
			credentials: 'same-origin',
			headers: authHeaders(),
		});
		if (res.ok) {
			orders = await res.json();
			error = null;
		} else {
			error = `Failed to load orders (HTTP ${res.status}).`;
		}
	}

	async function quickExport(format: 'csv' | 'xlsx' | 'json'): Promise<void> {
		exporting = format;
		error = null;
		try {
			const res = await fetch('/api/admin/exports/download', {
				method: 'POST',
				credentials: 'same-origin',
				headers: authHeaders({ 'Content-Type': 'application/json' }),
				body: JSON.stringify({ dataset: 'orders', format, mode: 'all' }),
			});
			if (!res.ok) {
				let msg = `Export failed (HTTP ${res.status}).`;
				try {
					const data = await res.json();
					if (typeof data?.error === 'string' && data.error) msg = data.error;
				} catch {
					// keep default message
				}
				throw new Error(msg);
			}
			const blob = await res.blob();
			const url = URL.createObjectURL(blob);
			try {
				const a = document.createElement('a');
				a.href = url;
				a.download = `orders-export.${format}`;
				document.body.appendChild(a);
				a.click();
				a.remove();
			} finally {
				URL.revokeObjectURL(url);
			}
		} catch (e) {
			error = e instanceof Error ? e.message : 'Export failed.';
		} finally {
			exporting = null;
		}
	}

	$effect(() => {
		void load();
	});
</script>

<section class="ecommerce-orders-admin space-y-4">
	<div class="flex flex-wrap items-center justify-between gap-2">
		<h1>Orders, Refunds &amp; RMAs</h1>
		<div class="flex flex-wrap gap-2">
			<button type="button" disabled={Boolean(exporting)} onclick={() => void quickExport('csv')}>
				{exporting === 'csv' ? 'Exporting…' : 'Export CSV'}
			</button>
			<button type="button" disabled={Boolean(exporting)} onclick={() => void quickExport('xlsx')}>
				{exporting === 'xlsx' ? 'Exporting…' : 'Export Excel'}
			</button>
			<button type="button" disabled={Boolean(exporting)} onclick={() => void quickExport('json')}>
				{exporting === 'json' ? 'Exporting…' : 'Export JSON'}
			</button>
			<a href="#/data-export?dataset=orders">Filter &amp; Export…</a>
		</div>
	</div>
	{#if error}<p role="alert">{error}</p>{/if}
	<ul>
		{#each orders as o (o.id)}
			<li>{o.orderNumber} — {o.state} ({(o.totalMinor / 100).toFixed(2)} {o.currencyCode})</li>
		{/each}
	</ul>
</section>
