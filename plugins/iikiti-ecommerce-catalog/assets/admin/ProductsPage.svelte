<script lang="ts">
	import { ImpactGraphModal } from '@iikiti/ui';
	import { ApiClient as SharedApiClient } from '$lib/api';

	interface ApiClientLike {
		token?: string;
		baseUrl?: string;
		siteHost?: string;
		siteScheme?: string;
		getToken?: () => string | null;
		getSiteHost?: () => string | null;
		getReferenceImpact?: SharedApiClient['getReferenceImpact'];
	}

	let { api }: { api?: ApiClientLike } = $props();
	let items = $state<Array<{ id: number; slug: string; productKind: string }>>([]);
	let exporting = $state<string | null>(null);
	let error = $state<string | null>(null);
	let inspectingProduct = $state<{ id: number; slug: string } | null>(null);

	const refApiClient = $derived.by(() => {
		if (!api) return null;
		if (typeof api.getReferenceImpact === 'function') return api as SharedApiClient;
		const token = api.getToken?.() ?? api.token ?? '';
		const siteHost = api.getSiteHost?.() ?? api.siteHost ?? '';
		return new SharedApiClient(token, api.baseUrl || '/api', false, siteHost, api.siteScheme || 'https');
	});

	function authHeaders(extra: Record<string, string> = {}): Record<string, string> {
		const headers: Record<string, string> = { ...extra };
		const token = api?.getToken?.() ?? api?.token;
		if (token) headers['X-AUTH-TOKEN'] = token;
		const siteHost = api?.getSiteHost?.() ?? api?.siteHost;
		if (siteHost) headers['X-SITE-HOST'] = siteHost;
		return headers;
	}

	async function load(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/products', {
			credentials: 'same-origin',
			headers: authHeaders(),
		});
		if (res.ok) {
			items = await res.json();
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
				body: JSON.stringify({ dataset: 'products', format, mode: 'all' }),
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
				a.download = `products-export.${format}`;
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

<section class="ecommerce-products-admin space-y-4">
	<div class="flex flex-wrap items-center justify-between gap-2">
		<h1>Products &amp; Variants</h1>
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
			<a href="#/data-export?dataset=products">Filter &amp; Export…</a>
		</div>
	</div>
	{#if error}<p role="alert">{error}</p>{/if}
	<ul>
		{#each items as item (item.id)}
			<li class="flex items-center gap-2">
				<span>{item.slug} ({item.productKind})</span>
				<button
					type="button"
					class="text-xs text-accent hover:underline"
					onclick={() => (inspectingProduct = { id: item.id, slug: item.slug })}
				>
					Used By
				</button>
			</li>
		{/each}
	</ul>

	<ImpactGraphModal
		open={inspectingProduct !== null}
		targetType="product"
		targetId={inspectingProduct?.id ?? ''}
		targetLabel={inspectingProduct?.slug ?? ''}
		action="inspect"
		apiClient={refApiClient}
		onClose={() => (inspectingProduct = null)}
	/>
</section>
