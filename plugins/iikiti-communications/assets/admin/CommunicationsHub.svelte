<script lang="ts">
	type Tab = 'templates' | 'senders' | 'transports' | 'deliveries' | 'suppressions' | 'lists' | 'campaigns';

	interface FieldDescriptor {
		key: string;
		label: string;
		type: string;
		required: boolean;
		default: string | number | boolean | null;
		help: string;
		options: Array<{ value: string; label: string }>;
		secret: boolean;
		connectedAccountProvider: string | null;
	}

	interface ProviderDescriptor {
		key: string;
		label: string;
		description: string;
		pluginSlug: string | null;
		authType: string;
		connectedAccountProviderKey: string | null;
		supportsWebhooks: boolean;
		webhookHelp: string;
		configFields: FieldDescriptor[];
		secretFields: FieldDescriptor[];
	}

	interface TransportRow {
		id: number;
		siteId: number;
		name: string;
		provider: string;
		categories: string[];
		priority: number;
		enabled: boolean;
		config: Record<string, unknown>;
		webhookUrl: string | null;
		hasSecret: boolean;
	}

	interface DeliveryRow {
		id: number;
		sender_key: string;
		category: string;
		recipient: string;
		subject: string | null;
		status: string;
		transport_id: number | null;
		last_provider_key: string | null;
		attempt_count: number;
		last_error_code: string | null;
		has_copy: boolean;
		queued_at: string;
		error: string | null;
	}

	const API_BASE = '/api/admin/plugins/iikiti-communications';
	const CATEGORIES = ['security', 'transactional', 'system', 'marketing'] as const;

	let activeTab = $state<Tab>('templates');
	let loading = $state(false);
	let error = $state<string | null>(null);
	let statusMessage = $state<string | null>(null);

	let templates = $state<Array<{ id: number; name: string; kind: string; senderKey: string | null; subject: string | null }>>([]);
	let senders = $state<Array<{ key: string; label: string; ownerPlugin: string; category: string; critical: boolean; enabled: boolean; templateId: number | null }>>([]);
	let transports = $state<TransportRow[]>([]);
	let providers = $state<ProviderDescriptor[]>([]);
	let connectedAccounts = $state<Array<{ id: number; label: string; provider: string; status: string }>>([]);
	let isGlobalAdmin = $state(false);
	let deliveries = $state<DeliveryRow[]>([]);
	let suppressions = $state<Array<{ id: number; email_hash: string; reason: string; source: string; created_at: string }>>([]);
	let lists = $state<Array<{ id: number; name: string; slug: string; doubleOptIn: boolean; consentVersion: string }>>([]);
	let campaigns = $state<Array<{ id: number; name: string; kind: string; status: string; listId: number | null; templateId: number | null }>>([]);

	let previewHtml = $state<string | null>(null);
	let previewSubject = $state<string>('');
	let previewMode = $state<'desktop' | 'mobile'>('desktop');

	// Transport editor state
	let showTransportForm = $state(false);
	let editingTransportId = $state<number | null>(null);
	let formProvider = $state('smtp');
	let formName = $state('');
	let formPriority = $state(10);
	let formEnabled = $state(true);
	let formGlobal = $state(false);
	let formCategories = $state<string[]>([]);
	let formConfig = $state<Record<string, unknown>>({});
	let formSecrets = $state<Record<string, string>>({});

	let resendTransportId = $state<Record<number, string>>({});
	let busy = $state(false);

	const activeProviderDescriptor = $derived(providers.find((p) => p.key === formProvider) ?? null);

	async function apiFetch<T>(path: string, init?: RequestInit): Promise<T> {
		const res = await fetch(`${API_BASE}${path}`, {
			headers: { 'Content-Type': 'application/json', ...(init?.headers ?? {}) },
			...init,
		});
		const text = await res.text();
		let data: Record<string, unknown> = {};
		try {
			data = text ? (JSON.parse(text) as Record<string, unknown>) : {};
		} catch {
			if (!res.ok) {
				throw new Error(`Request failed (${res.status})`);
			}
		}
		if (!res.ok) {
			throw new Error(typeof data.error === 'string' ? data.error : `Request failed (${res.status})`);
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
				const [tRes, pRes] = await Promise.all([
					apiFetch<{ transports: TransportRow[] }>('/transports'),
					apiFetch<{ providers: ProviderDescriptor[]; connectedAccounts: typeof connectedAccounts; isGlobalAdmin: boolean }>('/transports/providers'),
				]);
				transports = tRes.transports;
				providers = pRes.providers;
				connectedAccounts = pRes.connectedAccounts;
				isGlobalAdmin = pRes.isGlobalAdmin;
			} else if (tab === 'deliveries') {
				const [dRes, tRes] = await Promise.all([
					apiFetch<{ deliveries: DeliveryRow[] }>('/deliveries'),
					apiFetch<{ transports: TransportRow[] }>('/transports'),
				]);
				deliveries = dRes.deliveries;
				transports = tRes.transports;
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

	function openNewTransport() {
		editingTransportId = null;
		formProvider = providers[0]?.key ?? 'smtp';
		formName = '';
		formPriority = 10;
		formEnabled = true;
		formGlobal = false;
		formCategories = [];
		formConfig = {};
		formSecrets = {};
		initDefaultsForProvider(formProvider);
		showTransportForm = true;
	}

	function openEditTransport(t: TransportRow) {
		editingTransportId = t.id;
		formProvider = t.provider;
		formName = t.name;
		formPriority = t.priority;
		formEnabled = t.enabled;
		formGlobal = t.siteId === 0;
		formCategories = [...t.categories];
		formConfig = { ...t.config };
		formSecrets = {};
		showTransportForm = true;
	}

	function initDefaultsForProvider(key: string) {
		const desc = providers.find((p) => p.key === key);
		if (!desc) return;
		const next: Record<string, unknown> = {};
		for (const f of desc.configFields) {
			if (f.default !== null && f.default !== undefined) {
				next[f.key] = f.default;
			}
		}
		formConfig = next;
		formSecrets = {};
	}

	function toggleCategory(cat: string) {
		if (formCategories.includes(cat)) {
			formCategories = formCategories.filter((c) => c !== cat);
		} else {
			formCategories = [...formCategories, cat];
		}
	}

	async function saveTransport() {
		if (busy) return;
		busy = true;
		error = null;
		statusMessage = null;
		const secrets: Record<string, string> = {};
		for (const [k, v] of Object.entries(formSecrets)) {
			if (v.trim() !== '') {
				secrets[k] = v;
			}
		}

		try {
			if (editingTransportId === null) {
				await apiFetch('/transports', {
					method: 'POST',
					body: JSON.stringify({
						name: formName,
						provider: formProvider,
						priority: Number(formPriority),
						enabled: formEnabled,
						global: formGlobal,
						categories: formCategories,
						config: formConfig,
						secrets,
					}),
				});
				statusMessage = 'Email transport created.';
			} else {
				await apiFetch(`/transports/${editingTransportId}`, {
					method: 'PUT',
					body: JSON.stringify({
						name: formName,
						priority: Number(formPriority),
						enabled: formEnabled,
						categories: formCategories,
						config: formConfig,
						secrets,
					}),
				});
				statusMessage = `Email transport #${editingTransportId} updated.`;
			}
			showTransportForm = false;
			await loadTab('transports');
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to save transport.';
		} finally {
			busy = false;
		}
	}

	async function deleteTransport(id: number) {
		if (busy) return;
		if (typeof window !== 'undefined' && !window.confirm(`Delete email transport #${id} and its stored credentials?`)) {
			return;
		}
		busy = true;
		error = null;
		statusMessage = null;
		try {
			await apiFetch(`/transports/${id}`, { method: 'DELETE' });
			statusMessage = `Email transport #${id} deleted.`;
			await loadTab('transports');
		} catch (e) {
			error = e instanceof Error ? e.message : 'Delete failed.';
		} finally {
			busy = false;
		}
	}

	async function testTransport(id: number) {
		if (busy) return;
		busy = true;
		error = null;
		statusMessage = null;
		try {
			const res = await apiFetch<{ ok: boolean; status: string; providerMessageId?: string; error?: string }>(`/transports/${id}/test`, { method: 'POST' });
			statusMessage = `Transport #${id} test: ${res.status}${res.providerMessageId ? ` (${res.providerMessageId})` : ''}`;
		} catch (e) {
			error = e instanceof Error ? e.message : 'Test send failed.';
		} finally {
			busy = false;
		}
	}

	async function resendDelivery(id: number) {
		if (busy) return;
		busy = true;
		error = null;
		statusMessage = null;
		const overrideTid = resendTransportId[id] ? Number(resendTransportId[id]) : null;
		try {
			const res = await apiFetch<{ status: string; error?: string }>(`/deliveries/${id}/resend`, {
				method: 'POST',
				body: JSON.stringify(
					overrideTid ? { transportId: overrideTid, strategy: 'specific_transport' } : { strategy: 'default' },
				),
			});
			statusMessage = `Message #${id} resend status: ${res.status}${res.error ? ` (${res.error})` : ''}`;
			await loadTab('deliveries');
		} catch (e) {
			error = e instanceof Error ? e.message : 'Resend failed.';
		} finally {
			busy = false;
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
		<p>Visual email templates, sender policies, multi-provider transports, delivery monitor, resend workflows, subscriber lists, and campaigns.</p>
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
			<div class="comm-section-head">
				<h2>Email Transports</h2>
				<div class="comm-actions">
					<a class="comm-link-btn" href="#/pipelines?group=Communications&scope=global">Email Failover &amp; Alert Pipelines</a>
					<button type="button" class="primary" onclick={openNewTransport}>Add Transport</button>
				</div>
			</div>
			<p class="muted">Additional relay providers (Amazon SES, SendGrid, Mailgun, Google Workspace, Microsoft 365, Postmark, Resend) can be enabled from Plugins.</p>

			{#if showTransportForm}
				<div class="comm-form-card">
					<h3>{editingTransportId === null ? 'Add Email Transport' : `Edit Transport #${editingTransportId}`}</h3>
					<div class="comm-field-grid">
						<label>
							Name
							<input type="text" bind:value={formName} placeholder="Primary Relay" />
						</label>
						<label>
							Provider
							<select
								bind:value={formProvider}
								disabled={editingTransportId !== null}
								onchange={() => initDefaultsForProvider(formProvider)}
							>
								{#each providers as p}
									<option value={p.key}>{p.label}</option>
								{/each}
							</select>
						</label>
						<label>
							Priority (lower runs first)
							<input type="number" bind:value={formPriority} />
						</label>
						<label class="checkbox-row">
							<input type="checkbox" bind:checked={formEnabled} /> Enabled
						</label>
						{#if isGlobalAdmin && editingTransportId === null}
							<label class="checkbox-row">
								<input type="checkbox" bind:checked={formGlobal} /> Global transport (all sites)
							</label>
						{/if}
					</div>

					<fieldset class="comm-fieldset">
						<legend>Categories (leave empty for all)</legend>
						{#each CATEGORIES as cat}
							<label class="checkbox-inline">
								<input type="checkbox" checked={formCategories.includes(cat)} onchange={() => toggleCategory(cat)} /> {cat}
							</label>
						{/each}
					</fieldset>

					{#if activeProviderDescriptor}
						<p class="muted">{activeProviderDescriptor.description}</p>
						{#if activeProviderDescriptor.supportsWebhooks && activeProviderDescriptor.webhookHelp}
							<p class="muted"><strong>Webhooks:</strong> {activeProviderDescriptor.webhookHelp}</p>
						{/if}
						<div class="comm-field-grid">
							{#each activeProviderDescriptor.configFields as field}
								<label class={field.type === 'boolean' ? 'checkbox-row' : ''}>
									{#if field.type === 'boolean'}
										<input
											type="checkbox"
											checked={Boolean(formConfig[field.key] ?? field.default ?? false)}
											onchange={(e) => (formConfig = { ...formConfig, [field.key]: (e.currentTarget as HTMLInputElement).checked })}
										/>
										{field.label}
									{:else if field.type === 'select'}
										{field.label}
										<select
											value={String(formConfig[field.key] ?? field.default ?? '')}
											onchange={(e) => (formConfig = { ...formConfig, [field.key]: (e.currentTarget as HTMLSelectElement).value })}
										>
											{#each field.options as opt}
												<option value={opt.value}>{opt.label}</option>
											{/each}
										</select>
									{:else if field.type === 'connected_account'}
										{field.label}
										<select
											value={String(formConfig[field.key] ?? '')}
											onchange={(e) => (formConfig = { ...formConfig, [field.key]: Number((e.currentTarget as HTMLSelectElement).value) || '' })}
										>
											<option value="">Select connected account…</option>
											{#each connectedAccounts.filter((a) => !field.connectedAccountProvider || a.provider === field.connectedAccountProvider) as acc}
												<option value={acc.id}>{acc.label} ({acc.status})</option>
											{/each}
										</select>
									{:else if field.type === 'number'}
										{field.label}
										<input
											type="number"
											required={field.required}
											value={String(formConfig[field.key] ?? field.default ?? '')}
											oninput={(e) => {
												const v = (e.currentTarget as HTMLInputElement).value;
												formConfig = { ...formConfig, [field.key]: v === '' ? '' : Number(v) };
											}}
										/>
									{:else}
										{field.label}
										<input
											type={field.type === 'email' ? 'email' : 'text'}
											required={field.required}
											value={String(formConfig[field.key] ?? field.default ?? '')}
											oninput={(e) => (formConfig = { ...formConfig, [field.key]: (e.currentTarget as HTMLInputElement).value })}
										/>
									{/if}
									{#if field.help}
										<small class="muted">{field.help}</small>
									{/if}
								</label>
							{/each}

							{#each activeProviderDescriptor.secretFields as field}
								<label>
									{field.label} {editingTransportId !== null ? '(leave blank to keep existing)' : ''}
									<input
										type="password"
										autocomplete="new-password"
										value={formSecrets[field.key] ?? ''}
										oninput={(e) => (formSecrets = { ...formSecrets, [field.key]: (e.currentTarget as HTMLInputElement).value })}
									/>
								</label>
							{/each}
						</div>
					{:else}
						<p class="muted">The provider plugin for <code>{formProvider}</code> is not currently active for this scope. Enable it under Plugins to edit its settings.</p>
					{/if}

					<div class="comm-form-actions">
						<button type="button" class="primary" disabled={busy || !activeProviderDescriptor} onclick={saveTransport}>Save Transport</button>
						<button type="button" onclick={() => (showTransportForm = false)}>Cancel</button>
					</div>
				</div>
			{/if}

			<table>
				<thead><tr><th>Name</th><th>Provider</th><th>Scope</th><th>Categories</th><th>Priority</th><th>Webhook URL</th><th>Credentials</th><th>Actions</th></tr></thead>
				<tbody>
					{#each transports as t}
						<tr>
							<td>{t.name} {#if !t.enabled}<span class="badge">Disabled</span>{/if}</td>
							<td>{t.provider.toUpperCase()}</td>
							<td>{t.siteId === 0 ? 'Global' : 'Site'}</td>
							<td>{t.categories.length ? t.categories.join(', ') : 'all'}</td>
							<td>{t.priority}</td>
							<td><code>{t.webhookUrl ?? '—'}</code></td>
							<td>{t.hasSecret ? 'Configured (masked)' : 'None / OAuth'}</td>
							<td>
								{#if isGlobalAdmin || t.siteId !== 0}
									<button type="button" disabled={busy} onclick={() => testTransport(t.id)}>Test</button>
									<button type="button" disabled={busy} onclick={() => openEditTransport(t)}>Edit</button>
									<button type="button" disabled={busy} onclick={() => deleteTransport(t.id)}>Delete</button>
								{:else}
									<span class="muted">Global (read-only)</span>
								{/if}
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else if activeTab === 'deliveries'}
		<section>
			<div class="comm-section-head">
				<h2>Delivery Monitor</h2>
				<a class="comm-link-btn" href="#/pipelines?group=Communications">Email Failure Pipelines</a>
			</div>
			<table>
				<thead><tr><th>ID</th><th>Sender / Subject</th><th>Recipient</th><th>Provider</th><th>Attempts</th><th>Status</th><th>Error</th><th>Resend</th></tr></thead>
				<tbody>
					{#each deliveries as d}
						<tr>
							<td>#{d.id}</td>
							<td><code>{d.sender_key}</code>{#if d.subject}<div class="muted">{d.subject}</div>{/if}</td>
							<td>{d.recipient}</td>
							<td>{d.last_provider_key ?? '—'}</td>
							<td>{d.attempt_count ?? 0}</td>
							<td>{d.status}{#if d.last_error_code} <span class="badge">{d.last_error_code}</span>{/if}</td>
							<td>{d.error ?? '—'}</td>
							<td>
								{#if d.has_copy}
									<div class="comm-resend-cell">
										<select bind:value={resendTransportId[d.id]}>
											<option value="">Default route</option>
											{#each transports.filter((t) => t.enabled) as t}
												<option value={String(t.id)}>{t.name} ({t.provider})</option>
											{/each}
										</select>
										<button type="button" disabled={busy} onclick={() => resendDelivery(d.id)}>Resend</button>
									</div>
								{:else}
									<span class="muted">No copy</span>
								{/if}
							</td>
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
	.comm-hub { padding: 1.5rem; max-width: 1280px; }
	.comm-tabs { display: flex; gap: 0.5rem; margin: 1rem 0; flex-wrap: wrap; }
	.comm-tabs button { padding: 0.5rem 0.9rem; border: 1px solid #d1d5db; background: #fff; border-radius: 6px; cursor: pointer; }
	.comm-tabs button.active { background: #111827; color: #fff; border-color: #111827; }
	.comm-section-head { display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; }
	.comm-actions { display: flex; gap: 0.5rem; align-items: center; }
	.comm-link-btn { padding: 0.45rem 0.8rem; border: 1px solid #d1d5db; border-radius: 6px; text-decoration: none; color: #111827; background: #f9fafb; font-size: 0.875rem; }
	button.primary { background: #111827; color: #fff; border: 1px solid #111827; padding: 0.45rem 0.9rem; border-radius: 6px; cursor: pointer; }
	.comm-alert { padding: 0.75rem 1rem; border-radius: 6px; margin-bottom: 1rem; }
	.comm-error { background: #fef2f2; color: #991b1b; }
	.comm-ok { background: #ecfdf5; color: #065f46; }
	.comm-form-card { border: 1px solid #d1d5db; border-radius: 8px; padding: 1rem; margin: 1rem 0; background: #f9fafb; }
	.comm-field-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 0.75rem; margin: 0.75rem 0; }
	.comm-field-grid label { display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.875rem; }
	.comm-field-grid label.checkbox-row { flex-direction: row; align-items: center; gap: 0.4rem; }
	.comm-fieldset { border: 1px solid #e5e7eb; border-radius: 6px; padding: 0.5rem 0.75rem; margin: 0.5rem 0; }
	.checkbox-inline { display: inline-flex; align-items: center; gap: 0.3rem; margin-right: 1rem; font-size: 0.875rem; }
	.comm-form-actions { display: flex; gap: 0.5rem; margin-top: 0.75rem; }
	.comm-resend-cell { display: flex; gap: 0.3rem; align-items: center; }
	.muted { color: #6b7280; font-size: 0.8rem; }
	table { width: 100%; border-collapse: collapse; margin-top: 0.5rem; }
	th, td { text-align: left; padding: 0.5rem; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
	.badge { display: inline-block; padding: 0.1rem 0.4rem; font-size: 0.75rem; background: #fef3c7; color: #92400e; border-radius: 4px; margin-left: 0.3rem; }
	.comm-preview { margin-top: 1rem; padding: 1rem; border: 1px solid #e5e7eb; border-radius: 8px; background: #f9fafb; }
	.comm-preview-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem; }
</style>
