<script lang="ts">
	import { onMount } from 'svelte';

	let tab = $state<'businesses' | 'locations' | 'variables'>('businesses');
	let businesses = $state<any[]>([]);
	let locations = $state<any[]>([]);
	let variables = $state<any[]>([]);
	let loading = $state(true);
	let error = $state('');

	async function load() {
		loading = true;
		error = '';
		try {
			const res = await fetch('/api/admin/business-locations', { credentials: 'same-origin' });
			if (!res.ok) throw new Error(`HTTP ${res.status}`);
			const data = await res.json();
			businesses = Array.isArray(data.businesses) ? data.businesses : [];
			locations = Array.isArray(data.locations) ? data.locations : [];
			variables = Array.isArray(data.variables) ? data.variables : [];
		} catch (e: any) {
			error = e?.message ?? 'Failed to load businesses and locations.';
		} finally {
			loading = false;
		}
	}

	onMount(() => {
		void load();
	});
</script>

<section class="iikiti-biz-admin">
	<header class="iikiti-biz-admin__header">
		<h1>Businesses &amp; Local Locations</h1>
		<nav class="iikiti-biz-admin__tabs" role="tablist">
			<button type="button" role="tab" aria-selected={tab === 'businesses'} onclick={() => (tab = 'businesses')}>
				Businesses ({businesses.length})
			</button>
			<button type="button" role="tab" aria-selected={tab === 'locations'} onclick={() => (tab = 'locations')}>
				Locations ({locations.length})
			</button>
			<button type="button" role="tab" aria-selected={tab === 'variables'} onclick={() => (tab = 'variables')}>
				Dynamic Variables ({variables.length})
			</button>
		</nav>
	</header>

	{#if loading}
		<p>Loading…</p>
	{:else if error}
		<p role="alert">{error}</p>
	{:else if tab === 'businesses'}
		{#if businesses.length === 0}
			<p>No businesses configured yet. Use the API or add your primary business profile.</p>
		{:else}
			<ul>
				{#each businesses as biz (biz.id)}
					<li>
						<strong>{biz.companyName}</strong> ({biz.slug}) — {biz.legalName || 'No legal name'} · {biz.primaryPhone || 'No phone'}
					</li>
				{/each}
			</ul>
		{/if}
	{:else if tab === 'locations'}
		{#if locations.length === 0}
			<p>No local locations configured yet.</p>
		{:else}
			<ul>
				{#each locations as loc (loc.id)}
					<li>
						<strong>{loc.locationName}</strong> ({loc.slug}) — {loc.primaryPhone || 'No phone'}
					</li>
				{/each}
			</ul>
		{/if}
	{:else}
		<table>
			<thead>
				<tr><th>Group</th><th>Label</th><th>Token</th><th>Example</th></tr>
			</thead>
			<tbody>
				{#each variables as v (v.fullKey)}
					<tr>
						<td>{v.group}</td>
						<td>{v.label}</td>
						<td><code>{v.token}</code></td>
						<td>{v.exampleValue}</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{/if}
</section>
