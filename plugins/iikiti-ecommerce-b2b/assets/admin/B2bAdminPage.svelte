<script lang="ts">
	type Tab = 'companies' | 'applications' | 'rfqs' | 'invoices';
	type ApiClient = { token?: string | null; siteHost?: string | null };

	let { api }: { api?: ApiClient } = $props();

	let activeTab = $state<Tab>('companies');
	let items = $state<Array<Record<string, unknown>>>([]);
	let loading = $state(false);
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

	function formatMoney(minor: unknown, currency: unknown): string {
		const amount = Number(minor ?? 0) / 100;
		return `${String(currency ?? 'USD')} ${amount.toFixed(2)}`;
	}

	async function load(tab: Tab): Promise<void> {
		activeTab = tab;
		loading = true;
		error = '';
		try {
			const res = await fetch(`/api/admin/ecommerce/b2b/${tab}`, {
				credentials: 'same-origin',
				headers: authHeaders(false),
			});
			if (!res.ok) {
				error = `Failed to load ${tab} (${res.status}).`;
				items = [];
				return;
			}
			const data = await res.json();
			items = Array.isArray(data) ? data : (Array.isArray(data.items) ? data.items : []);
		} catch {
			error = `Network error loading ${tab}.`;
			items = [];
		} finally {
			loading = false;
		}
	}

	async function postAction(path: string, body: Record<string, unknown> = {}, successMsg = 'Action completed.'): Promise<void> {
		error = '';
		notice = '';
		const res = await fetch(path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: authHeaders(true),
			body: JSON.stringify(body),
		});
		if (!res.ok) {
			const payload = await res.json().catch(() => ({}));
			error = String(payload.error ?? `Request failed (${res.status}).`);
			return;
		}
		notice = successMsg;
		await load(activeTab);
	}

	$effect(() => {
		void load('companies');
	});
</script>

<section class="ecommerce-b2b-admin">
	<h1>B2B Accounts, RFQs &amp; Net Terms</h1>
	<nav class="tabs" aria-label="B2B sections">
		<button type="button" onclick={() => load('companies')} aria-pressed={activeTab === 'companies'}>Companies</button>
		<button type="button" onclick={() => load('applications')} aria-pressed={activeTab === 'applications'}>Applications</button>
		<button type="button" onclick={() => load('rfqs')} aria-pressed={activeTab === 'rfqs'}>RFQs</button>
		<button type="button" onclick={() => load('invoices')} aria-pressed={activeTab === 'invoices'}>Invoices &amp; AR</button>
	</nav>

	{#if error}<p role="alert">{error}</p>{/if}
	{#if notice}<p role="status">{notice}</p>{/if}

	{#if loading}
		<p>Loading {activeTab}…</p>
	{:else if items.length === 0}
		<p>No {activeTab} found.</p>
	{:else if activeTab === 'companies'}
		<table>
			<thead>
				<tr><th>Name</th><th>Code</th><th>Status</th><th>Terms</th><th>Credit Used / Limit</th></tr>
			</thead>
			<tbody>
				{#each items as c (c.id)}
					<tr>
						<td>{c.name}</td>
						<td>{c.code}</td>
						<td>{c.status}</td>
						<td>{c.netTermsEnabled ? `Net-${c.paymentTermsDays}` : 'Disabled'}</td>
						<td>{formatMoney(c.creditUsedMinor, c.currencyCode)} / {formatMoney(c.creditLimitMinor, c.currencyCode)}</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{:else if activeTab === 'applications'}
		<table>
			<thead>
				<tr><th>Company</th><th>Contact</th><th>State</th><th>Actions</th></tr>
			</thead>
			<tbody>
				{#each items as app (app.id)}
					<tr>
						<td>{app.companyName}</td>
						<td>{app.contactName} ({app.contactEmail})</td>
						<td>{app.state}</td>
						<td>
							{#if app.state === 'pending'}
								<button type="button" onclick={() => postAction(`/api/admin/ecommerce/b2b/applications/${app.id}/approve`, {}, 'Application approved.')}>Approve</button>
								<button type="button" onclick={() => postAction(`/api/admin/ecommerce/b2b/applications/${app.id}/reject`, {}, 'Application rejected.')}>Reject</button>
							{/if}
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{:else if activeTab === 'rfqs'}
		<table>
			<thead>
				<tr><th>RFQ #</th><th>Company</th><th>State</th><th>Total</th><th>Actions</th></tr>
			</thead>
			<tbody>
				{#each items as rfq (rfq.id)}
					<tr>
						<td>{rfq.rfqNumber}</td>
						<td>#{rfq.companyId}</td>
						<td>{rfq.state}</td>
						<td>{formatMoney(rfq.totalMinor, rfq.currencyCode)}</td>
						<td>
							{#if rfq.state === 'submitted' || rfq.state === 'under_review'}
								<button type="button" onclick={() => postAction(`/api/admin/ecommerce/b2b/rfqs/${rfq.id}/reject`, {}, 'RFQ rejected.')}>Reject</button>
							{/if}
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{:else if activeTab === 'invoices'}
		<table>
			<thead>
				<tr><th>Invoice #</th><th>PO #</th><th>State</th><th>Balance / Total</th><th>Due</th><th>Actions</th></tr>
			</thead>
			<tbody>
				{#each items as inv (inv.id)}
					<tr>
						<td>{inv.invoiceNumber}</td>
						<td>{inv.poNumber ?? '—'}</td>
						<td>{inv.state}</td>
						<td>{formatMoney(inv.balanceMinor, inv.currencyCode)} / {formatMoney(inv.totalMinor, inv.currencyCode)}</td>
						<td>{inv.dueAt}</td>
						<td>
							<a href={`/api/admin/ecommerce/b2b/invoices/${inv.id}/download`} target="_blank" rel="noopener">Download</a>
							{#if inv.state !== 'paid' && inv.state !== 'void'}
								<button type="button" onclick={() => postAction(`/api/admin/ecommerce/b2b/invoices/${inv.id}/remind`, {}, 'Reminder queued.')}>Remind</button>
								<button type="button" onclick={() => postAction(`/api/admin/ecommerce/b2b/invoices/${inv.id}/void`, {}, 'Invoice voided.')}>Void</button>
							{/if}
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{/if}
</section>
