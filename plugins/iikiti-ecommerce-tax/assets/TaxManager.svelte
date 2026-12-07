<script lang="ts">
	type TaxSource = {
		sourceCode: string;
		enabled: boolean;
		endpointUrl: string | null;
		datasetVersion: string | null;
		lastStatus: string | null;
	};

	let sources = $state<TaxSource[]>([]);
	let statusMessage = $state<string | null>(null);

	async function loadSources(): Promise<void> {
		const res = await fetch('/api/admin/ecommerce/tax/sources', { credentials: 'same-origin' });
		if (res.ok) {
			const data = await res.json();
			sources = data.configured ?? [];
		}
	}

	function csrfHeaders(): Record<string, string> {
		const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
		return { 'X-CSRF-Token': token };
	}

	async function checkUpdates(code: string): Promise<void> {
		const res = await fetch(`/api/admin/ecommerce/tax/sources/${encodeURIComponent(code)}/check-updates`, {
			method: 'POST',
			credentials: 'same-origin',
			headers: csrfHeaders(),
		});
		const data = await res.json();
		statusMessage = data.message ?? (data.hasUpdate ? 'Update available' : 'Up to date');
		await loadSources();
	}

	async function syncNow(code: string): Promise<void> {
		const res = await fetch(`/api/admin/ecommerce/tax/sources/${encodeURIComponent(code)}/sync`, {
			method: 'POST',
			credentials: 'same-origin',
			headers: csrfHeaders(),
		});
		const data = await res.json();
		statusMessage = `Synced ${data.syncedCount ?? 0} rates (version ${data.datasetVersion ?? 'n/a'}).`;
		await loadSources();
	}

	$effect(() => {
		void loadSources();
	});
</script>

<section class="tax-manager">
	<h2>Tax Rate Sources</h2>
	{#if statusMessage}
		<p role="status">{statusMessage}</p>
	{/if}
	<ul>
		{#each sources as src (src.sourceCode)}
			<li>
				<strong>{src.sourceCode}</strong> — version: {src.datasetVersion ?? 'none'} ({src.lastStatus ?? 'idle'})
				<button type="button" onclick={() => checkUpdates(src.sourceCode)}>Check for Updates</button>
				<button type="button" onclick={() => syncNow(src.sourceCode)}>Sync Now</button>
			</li>
		{/each}
	</ul>
</section>
