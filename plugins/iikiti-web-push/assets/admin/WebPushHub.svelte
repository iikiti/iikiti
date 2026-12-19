<script lang="ts">
	import { onMount } from 'svelte';

	interface ApiClientLike {
		get: (path: string) => Promise<unknown>;
		post: (path: string, body?: unknown) => Promise<unknown>;
		put: (path: string, body?: unknown) => Promise<unknown>;
		delete: (path: string) => Promise<unknown>;
	}

	let { api }: { api?: ApiClientLike } = $props();

	interface StatusSummary {
		siteId: number;
		vapidConfigured: boolean;
		vapidPublicKey: string | null;
		vapidSubject: string | null;
		activeSubscriptions: number;
		enabledTopics: number;
	}

	interface TopicRow {
		id: number;
		slug: string;
		name: string;
		description: string | null;
		consentCategory: string;
		isDefault: boolean;
		autoPublishContentTypes: string[];
		enabled: boolean;
	}

	interface CampaignRow {
		id: number;
		title: string;
		body: string;
		clickUrl: string;
		consentCategory: string;
		sourceType: string;
		status: string;
		targetTopicIds: number[];
		totalTargeted: number;
		sentCount: number;
		failedCount: number;
		expiredCount: number;
		clickCount: number;
	}

	interface SubscriptionRow {
		id: number;
		userId: number | null;
		endpointMasked: string;
		locale: string | null;
		consentCategories: string[];
		userAgentFamily: string | null;
		status: string;
		failureCount: number;
	}

	let activeTab = $state<'campaigns' | 'topics' | 'subscriptions' | 'setup'>('campaigns');
	let status = $state<StatusSummary | null>(null);
	let topics = $state<TopicRow[]>([]);
	let campaigns = $state<CampaignRow[]>([]);
	let subscriptions = $state<SubscriptionRow[]>([]);
	let errorMessage = $state('');
	let successMessage = $state('');

	let vapidSubject = $state('mailto:admin@example.com');
	let newTopicSlug = $state('');
	let newTopicName = $state('');
	let newTopicCategory = $state<'marketing' | 'functional'>('marketing');
	let newTopicAutoTypes = $state('');

	let newCampaignTitle = $state('');
	let newCampaignBody = $state('');
	let newCampaignUrl = $state('/');
	let newCampaignCategory = $state<'marketing' | 'functional'>('marketing');
	let selectedTopicIds = $state<number[]>([]);

	async function request<T>(method: 'GET' | 'POST' | 'PUT' | 'DELETE', path: string, body?: unknown): Promise<T> {
		if (api) {
			if (method === 'GET') return (await api.get(`/admin/web-push${path}`)) as T;
			if (method === 'POST') return (await api.post(`/admin/web-push${path}`, body)) as T;
			if (method === 'PUT') return (await api.put(`/admin/web-push${path}`, body)) as T;
			return (await api.delete(`/admin/web-push${path}`)) as T;
		}
		const res = await fetch(`/api/admin/web-push${path}`, {
			method,
			headers: body !== undefined ? { 'Content-Type': 'application/json' } : undefined,
			body: body !== undefined ? JSON.stringify(body) : undefined,
		});
		if (!res.ok) {
			const data = await res.json().catch(() => ({}));
			throw new Error((data as { error?: string }).error ?? `Request failed (${res.status})`);
		}
		return (await res.json()) as T;
	}

	function parseInitialTab(): void {
		const hash = window.location.hash;
		const qIdx = hash.indexOf('?');
		if (qIdx === -1) return;
		const params = new URLSearchParams(hash.slice(qIdx + 1));
		const tab = params.get('tab');
		if (tab === 'campaigns' || tab === 'topics' || tab === 'subscriptions' || tab === 'setup') {
			activeTab = tab;
		}
	}

	async function loadAll(): Promise<void> {
		errorMessage = '';
		try {
			const [sData, tData, cData, subData] = await Promise.all([
				request<StatusSummary>('GET', '/status'),
				request<TopicRow[]>('GET', '/topics'),
				request<CampaignRow[]>('GET', '/campaigns'),
				request<SubscriptionRow[]>('GET', '/subscriptions'),
			]);
			status = sData;
			if (sData?.vapidSubject) {
				vapidSubject = sData.vapidSubject;
			}
			topics = tData;
			campaigns = cData;
			subscriptions = subData;
		} catch (err) {
			errorMessage = err instanceof Error ? err.message : 'Failed to load Web Push data.';
		}
	}

	async function generateVapid(rotate: boolean): Promise<void> {
		errorMessage = '';
		successMessage = '';
		try {
			await request('POST', rotate ? '/vapid/rotate' : '/vapid/generate', { subject: vapidSubject });
			successMessage = rotate ? 'VAPID key rotated (previous key marked retiring).' : 'VAPID key generated.';
			await loadAll();
		} catch (err) {
			errorMessage = err instanceof Error ? err.message : 'Failed to generate/rotate VAPID key.';
		}
	}

	async function createTopic(): Promise<void> {
		errorMessage = '';
		const autoTypes = newTopicAutoTypes
			.split(',')
			.map((s) => s.trim())
			.filter(Boolean);
		try {
			await request('POST', '/topics', {
				slug: newTopicSlug,
				name: newTopicName,
				consentCategory: newTopicCategory,
				autoPublishContentTypes: autoTypes,
			});
			newTopicSlug = '';
			newTopicName = '';
			newTopicAutoTypes = '';
			await loadAll();
		} catch (err) {
			errorMessage = err instanceof Error ? err.message : 'Failed to create topic.';
		}
	}

	async function deleteTopic(id: number): Promise<void> {
		errorMessage = '';
		try {
			await request('DELETE', `/topics/${id}`);
			await loadAll();
		} catch (err) {
			errorMessage = err instanceof Error ? err.message : 'Failed to delete topic.';
		}
	}

	function toggleCampaignTopic(id: number): void {
		if (selectedTopicIds.includes(id)) {
			selectedTopicIds = selectedTopicIds.filter((t) => t !== id);
		} else {
			selectedTopicIds = [...selectedTopicIds, id];
		}
	}

	async function createCampaign(): Promise<void> {
		errorMessage = '';
		try {
			await request('POST', '/campaigns', {
				title: newCampaignTitle,
				body: newCampaignBody,
				clickUrl: newCampaignUrl,
				consentCategory: newCampaignCategory,
				targetTopicIds: selectedTopicIds,
			});
			newCampaignTitle = '';
			newCampaignBody = '';
			newCampaignUrl = '/';
			selectedTopicIds = [];
			await loadAll();
		} catch (err) {
			errorMessage = err instanceof Error ? err.message : 'Failed to create campaign.';
		}
	}

	async function sendCampaign(id: number): Promise<void> {
		errorMessage = '';
		try {
			await request('POST', `/campaigns/${id}/send`);
			successMessage = `Campaign #${id} queued for delivery.`;
			await loadAll();
		} catch (err) {
			errorMessage = err instanceof Error ? err.message : `Failed to send campaign #${id}.`;
		}
	}

	async function cancelCampaign(id: number): Promise<void> {
		errorMessage = '';
		try {
			await request('POST', `/campaigns/${id}/cancel`);
			successMessage = `Campaign #${id} cancelled.`;
			await loadAll();
		} catch (err) {
			errorMessage = err instanceof Error ? err.message : `Failed to cancel campaign #${id}.`;
		}
	}

	async function revokeSubscription(id: number): Promise<void> {
		errorMessage = '';
		try {
			await request('DELETE', `/subscriptions/${id}`);
			await loadAll();
		} catch (err) {
			errorMessage = err instanceof Error ? err.message : `Failed to revoke subscription #${id}.`;
		}
	}

	async function sendTest(id: number): Promise<void> {
		errorMessage = '';
		successMessage = '';
		try {
			const res = await request<{ outcome: string; httpStatus: number | null }>('POST', `/subscriptions/${id}/test`, {});
			successMessage = `Test push to #${id}: ${res.outcome} (HTTP ${res.httpStatus ?? 'n/a'}).`;
		} catch (err) {
			errorMessage = err instanceof Error ? err.message : `Test push failed for #${id}.`;
		}
	}

	onMount(() => {
		parseInitialTab();
		void loadAll();
	});
</script>

<div class="web-push-hub">
	<header class="hub-header">
		<div>
			<h1>Web Push Notifications</h1>
			<p class="subtitle">Consent-gated VAPID push notifications, topics, editorial auto-push, and Pipelines integration.</p>
		</div>
		<a class="pipeline-link" href="#/pipelines?group=Web%20Push">Manage Web Push Pipelines →</a>
	</header>

	{#if errorMessage}
		<div class="alert error">{errorMessage}</div>
	{/if}
	{#if successMessage}
		<div class="alert success">{successMessage}</div>
	{/if}

	<nav class="tabs">
		<button class:active={activeTab === 'campaigns'} onclick={() => (activeTab = 'campaigns')}>Campaigns</button>
		<button class:active={activeTab === 'topics'} onclick={() => (activeTab = 'topics')}>Topics & Auto-Push</button>
		<button class:active={activeTab === 'subscriptions'} onclick={() => (activeTab = 'subscriptions')}>Subscriptions</button>
		<button class:active={activeTab === 'setup'} onclick={() => (activeTab = 'setup')}>Setup & VAPID Keys</button>
	</nav>

	{#if activeTab === 'campaigns'}
		<section class="panel">
			<h2>New Campaign</h2>
			<div class="form-grid">
				<label>Title <input bind:value={newCampaignTitle} maxlength="120" /></label>
				<label>Body <input bind:value={newCampaignBody} maxlength="300" /></label>
				<label>Click URL <input bind:value={newCampaignUrl} /></label>
				<label>
					Consent Category
					<select bind:value={newCampaignCategory}>
						<option value="marketing">Marketing</option>
						<option value="functional">Functional (Editorial/Alerts)</option>
					</select>
				</label>
			</div>
			{#if topics.length > 0}
				<div class="topic-checks">
					<span>Target Topics:</span>
					{#each topics as t (t.id)}
						<label class="checkbox-inline">
							<input type="checkbox" checked={selectedTopicIds.includes(t.id)} onchange={() => toggleCampaignTopic(t.id)} />
							{t.name} ({t.consentCategory})
						</label>
					{/each}
				</div>
			{/if}
			<button class="primary" onclick={createCampaign}>Create Draft</button>

			<h2>Campaigns</h2>
			<table>
				<thead>
					<tr>
						<th>ID</th><th>Title</th><th>Source</th><th>Status</th><th>Targeted</th><th>Sent</th><th>Failed</th><th>Clicks</th><th>Actions</th>
					</tr>
				</thead>
				<tbody>
					{#each campaigns as c (c.id)}
						<tr>
							<td>{c.id}</td>
							<td>{c.title}</td>
							<td>{c.sourceType}</td>
							<td>{c.status}</td>
							<td>{c.totalTargeted}</td>
							<td>{c.sentCount}</td>
							<td>{c.failedCount}</td>
							<td>{c.clickCount}</td>
							<td class="actions">
								{#if c.status === 'draft' || c.status === 'scheduled'}
									<button onclick={() => sendCampaign(c.id)}>Send</button>
								{/if}
								{#if c.status === 'draft' || c.status === 'scheduled' || c.status === 'queued'}
									<button onclick={() => cancelCampaign(c.id)}>Cancel</button>
								{/if}
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else if activeTab === 'topics'}
		<section class="panel">
			<h2>Create Topic</h2>
			<div class="form-grid">
				<label>Slug <input bind:value={newTopicSlug} placeholder="breaking-news" /></label>
				<label>Name <input bind:value={newTopicName} placeholder="Breaking News" /></label>
				<label>
					Consent Category
					<select bind:value={newTopicCategory}>
						<option value="marketing">Marketing</option>
						<option value="functional">Functional</option>
					</select>
				</label>
				<label>Auto-Publish Types (comma-separated) <input bind:value={newTopicAutoTypes} placeholder="page, article" /></label>
			</div>
			<button class="primary" onclick={createTopic}>Add Topic</button>

			<h2>Topics</h2>
			<table>
				<thead>
					<tr><th>Slug</th><th>Name</th><th>Consent</th><th>Auto-Push Types</th><th>Enabled</th><th>Action</th></tr>
				</thead>
				<tbody>
					{#each topics as t (t.id)}
						<tr>
							<td>{t.slug}</td>
							<td>{t.name}</td>
							<td>{t.consentCategory}</td>
							<td>{t.autoPublishContentTypes.join(', ') || '—'}</td>
							<td>{t.enabled ? 'Yes' : 'No'}</td>
							<td><button onclick={() => deleteTopic(t.id)}>Delete</button></td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else if activeTab === 'subscriptions'}
		<section class="panel">
			<h2>Recent Subscriptions ({status?.activeSubscriptions ?? 0} active)</h2>
			<table>
				<thead>
					<tr><th>ID</th><th>Endpoint</th><th>Browser</th><th>Consent</th><th>Status</th><th>Failures</th><th>Actions</th></tr>
				</thead>
				<tbody>
					{#each subscriptions as s (s.id)}
						<tr>
							<td>{s.id}</td>
							<td>{s.endpointMasked}</td>
							<td>{s.userAgentFamily ?? '—'}</td>
							<td>{s.consentCategories.join(', ')}</td>
							<td>{s.status}</td>
							<td>{s.failureCount}</td>
							<td class="actions">
								{#if s.status === 'active'}
									<button onclick={() => sendTest(s.id)}>Test</button>
									<button onclick={() => revokeSubscription(s.id)}>Revoke</button>
								{/if}
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		</section>
	{:else}
		<section class="panel">
			<h2>VAPID Configuration</h2>
			<p>Status: <strong>{status?.vapidConfigured ? 'Configured' : 'Not configured'}</strong></p>
			{#if status?.vapidPublicKey}
				<p>Public Key: <code>{status.vapidPublicKey}</code></p>
			{/if}
			<label>VAPID Subject <input bind:value={vapidSubject} placeholder="mailto:admin@example.com" /></label>
			<div class="actions">
				<button class="primary" onclick={() => generateVapid(false)}>Generate Key</button>
				<button onclick={() => generateVapid(true)}>Rotate Key</button>
			</div>
		</section>
	{/if}
</div>

<style>
	.web-push-hub { display: flex; flex-direction: column; gap: 1rem; padding: 1.5rem; }
	.hub-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; }
	.subtitle { margin: 0.25rem 0 0; opacity: 0.75; }
	.pipeline-link { padding: 0.5rem 0.75rem; border: 1px solid currentColor; border-radius: 0.375rem; text-decoration: none; }
	.tabs { display: flex; gap: 0.5rem; border-bottom: 1px solid rgba(128, 128, 128, 0.25); padding-bottom: 0.5rem; }
	.tabs button.active { font-weight: 600; text-decoration: underline; }
	.panel { display: flex; flex-direction: column; gap: 0.75rem; }
	.form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 0.75rem; }
	.topic-checks { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem; font-size: 0.875rem; }
	.checkbox-inline { flex-direction: row; align-items: center; gap: 0.35rem; }
	label { display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.875rem; }
	table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
	th, td { text-align: left; padding: 0.5rem; border-bottom: 1px solid rgba(128, 128, 128, 0.2); }
	.actions { display: flex; gap: 0.5rem; }
	.alert { padding: 0.625rem 0.875rem; border-radius: 0.375rem; }
	.alert.error { background: rgba(220, 38, 38, 0.12); color: #b91c1c; }
	.alert.success { background: rgba(22, 163, 74, 0.12); color: #15803d; }
</style>
