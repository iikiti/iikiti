<script lang="ts">
	type Tab = 'templates' | 'senders' | 'transports' | 'deliveries' | 'suppressions' | 'lists' | 'campaigns';

	const API_BASE = '/api/admin/plugins/iikiti-communications';

	let activeTab = $state<Tab>('templates');
	let loading = $state(false);
	let error = $state<string | null>(null);
	let statusMessage = $state<string | null>(null);

	let templates = $state<Array<{ id: number; name: string; kind: string; senderKey: string | null; subject: string | null }>>([]);
	let senders = $state<Array<{ key: string; label: string; ownerPlugin: string; category: string; critical: boolean; enabled: boolean; templateId: number | null }>>([]);
	let transports = $state<Array<{ id: number; name: string; provider: string; categories: string[]; priority: number; enabled: boolean; webhookUrl: string; hasSecret: boolean }>>([]);
	let deliveries = $state<Array<{ id: number; sender_key: string; category: string; recipient: string; status: string; queued_at: string; error: string | null }>>([]);
	let suppressions = $state<Array<{ id: number; email_hash: string; reason: string; source: string; created_at: string }>>([]);
	let lists = $state<Array<{ id: number; name: string; slug: string; doubleOptIn: boolean; consentVersion: string }>>([]);
	let campaigns = $state<Array<{ id: number; name: string; kind: string; status: string; listId: number | null; templateId: number | null }>>([]);

	let previewHtml = $state<string | null>(null);
	let previewSubject = $state<string>('');
	let previewMode = $state<'desktop' | 'mobile'>('desktop');

	async function apiFetch<T>(path: string, init?: RequestInit): Promise<T> {
		const res = await fetch(`${API_BASE}${path}`, {
			headers: { 'Content-Type': 'application/json', ...(init?.headers ?? {}) },
			...init,
		});
		const data = await res.json();
		if (!res.ok) {
			throw new Error(data.error ?? `Request failed (${res.status})`);
		}
		return data as T;
	}

	async function loadTab(tab: Tab) {
		loading = true;
		error = null;
		try {
			if (tab === 'templates') {
				templates = (await apiFetch<{ templates: typeof templates }>('/templates')).templates;
			} else if (tab === 'senders') {
				senders = (await apiFetch<{ senders: typeof senders }>('/senders')).senders;
			} else if (tab === 'transports') {
				transports = (await apiFetch<{ transports: typeof transports }>('/transports')).transports;
			} else if (tab === 'deliveries') {
				deliveries = (await apiFetch<{ deliveries: typeof deliveries }>('/deliveries')).deliveries;
			} else if (tab === 'suppressions') {
				suppressions = (await apiFetch<{ suppressions: typeof suppressions }>('/suppressions')).suppressions;
			} else if (tab === 'lists') {
				lists = (await apiFetch<{ lists: typeof lists }>('/lists')).lists;
			} else if (tab === 'campaigns') {
				campaigns = (await apiFetch<{ campaigns: typeof campaigns }>('/campaigns')).campaigns;
			}
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load data.';
		} finally {
			loading = false;
		}
	}

	async function previewTemplate(id: number) {
		error = null;
		try {
			const res = await apiFetch<{ subject: string; html: string }>(`/templates/${id}/preview`, { method: 'POST' });
			previewSubject = res.subject;
			previewHtml = res.html;
		} catch (e) {
			error = e instanceof Error ? e.message : 'Preview failed.';
		}
	}

	async function testSendTemplate(id: number) {
		error = null;
		statusMessage = null;
		try {
			const res = await apiFetch<{ status: string; error?: string }>(`/templates/${id}/test-send`, { method: 'POST' });
			statusMessage = `Test send status: ${res.status}${res.error ? ` (${res.error})` : ''}`;
		} catch (e) {
			error = e instanceof Error ? e.message : 'Test send failed.';
		}
	}

	async function toggleSender(senderKey: string, enabled: boolean, templateId: number | null) {
		error = null;
		try {
			await apiFetch(`/senders/${encodeURIComponent(senderKey)}`, {
				method: 'PUT',
				body: JSON.stringify({ enabled, templateId }),
			});
			await loadTab('senders');
		} catch (e) {
			error = e instanceof Error ? e.message : 'Update failed.';
		}
	}

	$effect(() => {
		void loadTab(activeTab);
	});
</script>

<div class="comm-hub">
	<header class="comm-header">
		<h1>Communications Hub</h1>
		<p>Visual email templates, sender policies, multi-provider transports, delivery monitor, subscriber lists, and campaigns.</p>
	</header>

	<nav class="comm-tabs" aria-label="Communications sections">
		{#each (['templates', 'senders', 'transports', 'deliveries', 'suppressions', 'lists', 'campaigns'] as const) as tab}
			<button
				type="button"
				class:active={activeTab === tab}
				onclick={() => (activeTab = tab)}
			>
				{tab[0].toUpperCase() + tab.slice(1)}
			</button>
		{/each}
	</nav>

	{#if error}
		<div class="comm-alert comm-error" role="alert">{error}</div>
	{/if}
	{#if statusMessage}
		<div class="comm-alert comm-ok" role="status">{statusMessage}</div>
	{/if}

	{#if loading}
		<p>Loading…</p>
	{:else if activeTab === 'templates'}
		<section>
			<h2>Email Templates</h2>
			<table>
				<thead><tr><th>Name</th><th>Kind</th><th>Sender</th><th>Subject</th><th>Actions</th></tr></thead>
				<tbody>
					{#each templates as t}
						<tr>
							<td>{t.name}</td>
							<td>{t.kind}</td>
							<td>{t.senderKey ?? '—'}</td>
							<td>{t.subject ?? '—'}</td>
							<td>
								<button type="button" onclick={() => previewTemplate(t.id)}>Preview</button>
								<button type="button" onclick={() => testSendTemplate(t.id)}>Test Send</button>
							</td>
						</tr>
					{/each}
				</tbody>
			</table>

			{#if previewHtml !== null}
				<div class="comm-preview">
					<div class="comm-preview-bar">
						<strong>Subject: {previewSubject}</strong>
						<div>
							<button type="button" onclick={() => (previewMode = 'desktop')}>Desktop (600px)</button>
							<button type="button" onclick={() => (previewMode = 'mobile')}>Mobile (375px)</button>
							<button type="button" onclick={() => (previewHtml = null)}>Close</button>
						</div>
					</div>
					<iframe
						title="Email template preview"
						sandbox=""
						srcdoc={previewHtml}
						style={`width:${previewMode === 'mobile' ? '375px' : '640px'};height:480px;border:1px solid #d1d5db;background:#fff;`}
					></iframe>
				</div>
			{/if}
		</section>
	{:else if activeTab === 'senders'}
		<section>
			<h2>Registered Email Senders</h2>
			<table>
				<thead><tr><th>Key</th><th>Label</th><th>Owner</th><th>Category</th><th>Enabled</th></tr></thead>
				<tbody>
					{#each senders as s}
						<tr>
							<td><code>{s.key}</code></td>
							<td>{s.label} {#if s.critical}<span class="badge">Critical</span>{/if}</td>
							<td>{s.ownerPlugin}</td>
							<td>{s.category}</td>
							<td>
								<input
									type="checkbox"
									checked={s.enabled}
									disabled={s.critical}
									onchange={(e) => toggleSender(s.key, (e.currentTarget as HTMLInputElement).checked, s.templateId)}
								/>
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else if activeTab === 'transports'}
		<section>
			<h2>Email Transports</h2>
			<table>
				<thead><tr><th>Name</th><th>Provider</th><th>Categories</th><th>Priority</th><th>Webhook URL</th><th>Credentials</th></tr></thead>
				<tbody>
					{#each transports as t}
						<tr>
							<td>{t.name}</td>
							<td>{t.provider.toUpperCase()}</td>
							<td>{t.categories.length ? t.categories.join(', ') : 'all'}</td>
							<td>{t.priority}</td>
							<td><code>{t.webhookUrl}</code></td>
							<td>{t.hasSecret ? 'Configured (masked)' : 'None'}</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else if activeTab === 'deliveries'}
		<section>
			<h2>Delivery Monitor</h2>
			<table>
				<thead><tr><th>ID</th><th>Sender</th><th>Category</th><th>Recipient</th><th>Status</th><th>Queued</th><th>Error</th></tr></thead>
				<tbody>
					{#each deliveries as d}
						<tr>
							<td>#{d.id}</td>
							<td><code>{d.sender_key}</code></td>
							<td>{d.category}</td>
							<td>{d.recipient}</td>
							<td>{d.status}</td>
							<td>{d.queued_at}</td>
							<td>{d.error ?? '—'}</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else if activeTab === 'suppressions'}
		<section>
			<h2>Suppressions</h2>
			<table>
				<thead><tr><th>ID</th><th>Email Hash</th><th>Reason</th><th>Source</th><th>Created</th></tr></thead>
				<tbody>
					{#each suppressions as s}
						<tr>
							<td>#{s.id}</td>
							<td><code>{s.email_hash.slice(0, 18)}…</code></td>
							<td>{s.reason}</td>
							<td>{s.source}</td>
							<td>{s.created_at}</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else if activeTab === 'lists'}
		<section>
			<h2>Subscriber Lists</h2>
			<table>
				<thead><tr><th>Name</th><th>Slug</th><th>Double Opt-In</th><th>Consent Version</th></tr></thead>
				<tbody>
					{#each lists as l}
						<tr>
							<td>{l.name}</td>
							<td><code>{l.slug}</code></td>
							<td>{l.doubleOptIn ? 'Yes' : 'No'}</td>
							<td>{l.consentVersion}</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else if activeTab === 'campaigns'}
		<section>
			<h2>Campaigns</h2>
			<table>
				<thead><tr><th>Name</th><th>Kind</th><th>Status</th><th>List</th><th>Template</th></tr></thead>
				<tbody>
					{#each campaigns as c}
						<tr>
							<td>{c.name}</td>
							<td>{c.kind}</td>
							<td>{c.status}</td>
							<td>{c.listId ?? '—'}</td>
							<td>{c.templateId ?? '—'}</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{/if}
</div>

<style>
	.comm-hub { padding: 1.5rem; max-width: 1200px; }
	.comm-tabs { display: flex; gap: 0.5rem; margin: 1rem 0; flex-wrap: wrap; }
	.comm-tabs button { padding: 0.5rem 0.9rem; border: 1px solid #d1d5db; background: #fff; border-radius: 6px; cursor: pointer; }
	.comm-tabs button.active { background: #111827; color: #fff; border-color: #111827; }
	.comm-alert { padding: 0.75rem 1rem; border-radius: 6px; margin-bottom: 1rem; }
	.comm-error { background: #fef2f2; color: #991b1b; }
	.comm-ok { background: #ecfdf5; color: #065f46; }
	table { width: 100%; border-collapse: collapse; margin-top: 0.5rem; }
	th, td { text-align: left; padding: 0.5rem; border-bottom: 1px solid #e5e7eb; }
	.badge { display: inline-block; padding: 0.1rem 0.4rem; font-size: 0.75rem; background: #fef3c7; color: #92400e; border-radius: 4px; margin-left: 0.3rem; }
	.comm-preview { margin-top: 1rem; padding: 1rem; border: 1px solid #e5e7eb; border-radius: 8px; background: #f9fafb; }
	.comm-preview-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem; }
</style>
