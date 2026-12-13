<script>
	import { onMount } from 'svelte';

	let { api } = $props();

	let sites = $state([]);
	let siteId = $state(0);
	let connectors = $state([]);
	let bindings = $state([]);
	let events = $state([]);
	let loading = $state(true);
	let statusMessage = $state('');
	let error = $state('');

	async function loadSitesAndData() {
		loading = true;
		error = '';
		try {
			const sitesData = await api.request('/sites');
			const list = Array.isArray(sitesData?.member) ? sitesData.member : (Array.isArray(sitesData) ? sitesData : []);
			sites = list;
			if (siteId <= 0 && list.length > 0) {
				siteId = Number(list[0].id ?? 0);
			}
			await loadSiteData();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load sites.';
			loading = false;
		}
	}

	async function loadSiteData() {
		if (siteId <= 0) {
			loading = false;
			return;
		}
		loading = true;
		error = '';
		try {
			const [cData, bData, eData] = await Promise.all([
				api.request('/admin/connectors'),
				api.request(`/admin/connectors/bindings?siteId=${siteId}`),
				api.request(`/admin/connectors/events?siteId=${siteId}&limit=50`),
			]);
			connectors = cData?.connectors ?? [];
			bindings = bData?.bindings ?? [];
			events = eData?.events ?? [];
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load connectors.';
		} finally {
			loading = false;
		}
	}

	async function testBinding(id) {
		statusMessage = '';
		error = '';
		try {
			const data = await api.request(`/admin/connectors/bindings/${id}/test`, { method: 'POST' });
			statusMessage = data?.message ?? (data?.ok ? 'Connection test succeeded.' : 'Connection test failed.');
		} catch (e) {
			error = e instanceof Error ? e.message : 'Connection test failed.';
		}
	}

	async function triggerSync(id) {
		statusMessage = '';
		error = '';
		try {
			const data = await api.request(`/admin/connectors/bindings/${id}/sync`, { method: 'POST' });
			statusMessage = `Synced: ${data?.processed ?? 0} processed, ${data?.updated ?? 0} updated.`;
			await loadSiteData();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Manual sync failed.';
		}
	}

	onMount(loadSitesAndData);
</script>

<div class="connectors-admin">
	<h1>Native Connectors</h1>
	{#if sites.length > 0}
		<label>
			Site:
			<select bind:value={siteId} onchange={loadSiteData}>
				{#each sites as s (s.id)}
					<option value={Number(s.id)}>{s.name ?? s.host ?? `Site #${s.id}`}</option>
				{/each}
			</select>
		</label>
	{/if}
	{#if statusMessage}
		<p class="status">{statusMessage}</p>
	{/if}
	{#if error}
		<p class="error">{error}</p>
	{/if}
	{#if loading}
		<p>Loading connectors...</p>
	{:else}
		<section>
			<h2>Available Connectors ({connectors.length})</h2>
			<ul>
				{#each connectors as c (c.key)}
					<li><strong>{c.label}</strong> ({c.category}) — {c.supportedDirections.join(', ')}</li>
				{/each}
			</ul>
		</section>
		<section>
			<h2>Site Bindings ({bindings.length})</h2>
			{#each bindings as b (b.id)}
				<div class="binding-row">
					<strong>{b.name}</strong> [{b.connectorKey} / {b.direction}] — {b.lastStatus ?? 'never synced'}
					<button onclick={() => testBinding(b.id)}>Test</button>
					{#if b.direction !== 'outbound'}
						<button onclick={() => triggerSync(b.id)}>Sync Now</button>
					{/if}
				</div>
			{/each}
		</section>
		<section>
			<h2>Recent Sync Events ({events.length})</h2>
			<ul>
				{#each events as ev (ev.id)}
					<li>{ev.connectorKey} ({ev.direction}) {ev.eventKey} — {ev.status} {ev.errorSummary ? `(${ev.errorSummary})` : ''}</li>
				{/each}
			</ul>
		</section>
	{/if}
</div>
