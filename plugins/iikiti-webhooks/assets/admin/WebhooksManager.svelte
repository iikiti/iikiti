<script lang="ts">
	import { onMount } from 'svelte';
	import { PageHeader, Pagination } from '@iikiti/ui';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	interface WebhookSubscription {
		id: number;
		siteId: number;
		name: string;
		description: string | null;
		targetUrl: string;
		eventTypes: string[];
		customHeaders: Record<string, string>;
		enabled: boolean;
		maxRetries: number;
		timeoutSeconds: number;
		secretPrefix: string;
		secretRotatedAt: string | null;
		previousSecretExpiresAt: string | null;
		consecutiveFailures: number;
		circuitOpen: boolean;
		circuitOpenUntil: string | null;
		lastDeliveryAt: string | null;
		lastStatusCode: number | null;
		createdAt: string;
		updatedAt: string;
	}

	interface WebhookEventDescriptor {
		eventKey: string;
		category: string;
		label: string;
		description: string;
	}

	interface WebhookDelivery {
		id: number;
		siteId: number;
		subscriptionId: number;
		deliveryUuid: string;
		eventType: string;
		status: 'pending' | 'delivering' | 'succeeded' | 'retrying' | 'dead_letter' | 'cancelled';
		attemptCount: number;
		maxAttempts: number;
		nextAttemptAt: string | null;
		lastHttpStatus: number | null;
		lastError: string | null;
		lastDurationMs: number | null;
		isTest: boolean;
		replayedFromDeliveryId: number | null;
		payloadJson?: string;
		createdAt: string;
		completedAt: string | null;
	}

	interface WebhookDeliveryAttempt {
		id: number;
		attemptNumber: number;
		requestUrl: string;
		httpStatus: number | null;
		durationMs: number;
		responseHeadersExcerpt: Record<string, string> | null;
		responseBodyExcerpt: string | null;
		errorMessage: string | null;
		attemptedAt: string;
	}

	const BASE = '/admin/plugins/iikiti-webhooks';

	let { api }: Props = $props();

	let activeTab = $state<'subscriptions' | 'deliveries' | 'dead_letter'>('subscriptions');
	let errorMessage = $state<string | null>(null);
	let successMessage = $state<string | null>(null);
	let modalError = $state<string | null>(null);
	let copiedSecret = $state(false);

	let subscriptions = $state<WebhookSubscription[]>([]);
	let loadingSubs = $state(false);
	let eventCategories = $state<Record<string, WebhookEventDescriptor[]>>({});

	let deliveries = $state<WebhookDelivery[]>([]);
	let deliveriesTotal = $state(0);
	let deliveriesPage = $state(1);
	let deliveriesLimit = $state(25);
	let loadingDeliveries = $state(false);
	let filterStatus = $state<string>('');
	let filterSubId = $state<string>('');
	let selectedDeliveryIds = $state<number[]>([]);

	// Create/Edit Modal
	let showSubModal = $state(false);
	let editingSubId = $state<number | null>(null);
	let formName = $state('');
	let formDescription = $state('');
	let formTargetUrl = $state('');
	let formEventTypes = $state<string[]>(['content.published']);
	let formCustomHeadersJson = $state('{}');
	let formEnabled = $state(true);
	let formMaxRetries = $state(5);
	let formTimeoutSeconds = $state(10);
	let savingSub = $state(false);

	// Secret Modal
	let showSecretModal = $state(false);
	let secretSubId = $state<number | null>(null);
	let secretSubName = $state('');
	let revealedSecret = $state<string | null>(null);
	let previousSecretExpiresAt = $state<string | null>(null);
	let rotateGraceHours = $state(24);
	let loadingSecret = $state(false);

	// Delivery Detail Drawer
	let showDetailModal = $state(false);
	let detailDelivery = $state<WebhookDelivery | null>(null);
	let detailAttempts = $state<WebhookDeliveryAttempt[]>([]);
	let loadingDetail = $state(false);

	function clearAlerts() {
		errorMessage = null;
		successMessage = null;
		modalError = null;
	}

	async function loadEvents() {
		try {
			const res = await api.get<{ categories: Record<string, WebhookEventDescriptor[]> }>(`${BASE}/events`);
			eventCategories = res.categories ?? {};
		} catch (e: unknown) {
			errorMessage = e instanceof Error ? e.message : 'Failed to load webhook event catalog.';
		}
	}

	async function loadSubscriptions() {
		loadingSubs = true;
		try {
			const res = await api.get<{ items: WebhookSubscription[] }>(`${BASE}/subscriptions`);
			subscriptions = res.items ?? [];
		} catch (e: unknown) {
			errorMessage = e instanceof Error ? e.message : 'Failed to load webhook subscriptions.';
		} finally {
			loadingSubs = false;
		}
	}

	async function loadDeliveries() {
		loadingDeliveries = true;
		selectedDeliveryIds = [];
		try {
			const params = new URLSearchParams();
			params.set('page', String(deliveriesPage));
			params.set('limit', String(deliveriesLimit));
			const effectiveStatus = activeTab === 'dead_letter' ? 'dead_letter' : filterStatus;
			if (effectiveStatus) params.set('status', effectiveStatus);
			if (filterSubId) params.set('subscriptionId', filterSubId);

			const res = await api.get<{ items: WebhookDelivery[]; total: number }>(`${BASE}/deliveries?${params.toString()}`);
			deliveries = res.items ?? [];
			deliveriesTotal = res.total ?? 0;
		} catch (e: unknown) {
			errorMessage = e instanceof Error ? e.message : 'Failed to load webhook deliveries.';
		} finally {
			loadingDeliveries = false;
		}
	}

	function openCreateModal() {
		clearAlerts();
		editingSubId = null;
		formName = '';
		formDescription = '';
		formTargetUrl = 'https://';
		formEventTypes = ['content.published'];
		formCustomHeadersJson = '{}';
		formEnabled = true;
		formMaxRetries = 5;
		formTimeoutSeconds = 10;
		showSubModal = true;
	}

	function openEditModal(sub: WebhookSubscription) {
		clearAlerts();
		editingSubId = sub.id;
		formName = sub.name;
		formDescription = sub.description ?? '';
		formTargetUrl = sub.targetUrl;
		formEventTypes = [...sub.eventTypes];
		formCustomHeadersJson = JSON.stringify(sub.customHeaders ?? {}, null, 2);
		formEnabled = sub.enabled;
		formMaxRetries = sub.maxRetries;
		formTimeoutSeconds = sub.timeoutSeconds;
		showSubModal = true;
	}

	function toggleEventPattern(pattern: string) {
		if (formEventTypes.includes(pattern)) {
			formEventTypes = formEventTypes.filter((p) => p !== pattern);
		} else {
			formEventTypes = [...formEventTypes, pattern];
		}
	}

	async function saveSubscription(event?: SubmitEvent) {
		event?.preventDefault();
		modalError = null;
		let parsedHeaders: Record<string, string> = {};
		try {
			const parsed: unknown = JSON.parse(formCustomHeadersJson || '{}');
			if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
				modalError = 'Custom headers must be a JSON object.';
				return;
			}
			parsedHeaders = parsed as Record<string, string>;
		} catch {
			modalError = 'Custom headers must be valid JSON.';
			return;
		}

		savingSub = true;
		try {
			const body = {
				name: formName,
				description: formDescription || null,
				targetUrl: formTargetUrl,
				eventTypes: formEventTypes,
				customHeaders: parsedHeaders,
				enabled: formEnabled,
				maxRetries: Number(formMaxRetries),
				timeoutSeconds: Number(formTimeoutSeconds),
			};

			if (editingSubId === null) {
				const res = await api.post<{ subscription: WebhookSubscription; signingSecret: string }>(`${BASE}/subscriptions`, body);
				showSubModal = false;
				secretSubId = res.subscription.id;
				secretSubName = res.subscription.name;
				revealedSecret = res.signingSecret;
				previousSecretExpiresAt = null;
				copiedSecret = false;
				showSecretModal = true;
				successMessage = 'Webhook subscription created. Copy the signing secret now.';
			} else {
				await api.put(`${BASE}/subscriptions/${editingSubId}`, body);
				showSubModal = false;
				successMessage = 'Webhook subscription updated.';
			}
			await loadSubscriptions();
		} catch (e: unknown) {
			modalError = e instanceof Error ? e.message : 'Failed to save webhook subscription.';
		} finally {
			savingSub = false;
		}
	}

	async function deleteSubscription(sub: WebhookSubscription) {
		clearAlerts();
		if (!confirm(`Delete webhook subscription "${sub.name}"? Its signing secret and delivery history will be removed.`)) {
			return;
		}
		try {
			await api.delete(`${BASE}/subscriptions/${sub.id}`);
			successMessage = `Deleted webhook subscription "${sub.name}".`;
			await loadSubscriptions();
		} catch (e: unknown) {
			errorMessage = e instanceof Error ? e.message : 'Failed to delete subscription.';
		}
	}

	async function sendTestPing(sub: WebhookSubscription) {
		clearAlerts();
		try {
			const res = await api.post<{ deliveryId: number }>(`${BASE}/subscriptions/${sub.id}/test`, {});
			successMessage = `Test ping enqueued (Delivery #${res.deliveryId}).`;
		} catch (e: unknown) {
			errorMessage = e instanceof Error ? e.message : 'Failed to send test ping.';
		}
	}

	function openSecretModal(sub: WebhookSubscription) {
		clearAlerts();
		secretSubId = sub.id;
		secretSubName = sub.name;
		revealedSecret = null;
		previousSecretExpiresAt = sub.previousSecretExpiresAt;
		rotateGraceHours = 24;
		showSecretModal = true;
	}

	async function revealSecret() {
		if (secretSubId === null) return;
		modalError = null;
		copiedSecret = false;
		loadingSecret = true;
		try {
			const res = await api.post<{ signingSecret: string }>(`${BASE}/subscriptions/${secretSubId}/secret/reveal`, {});
			revealedSecret = res.signingSecret;
		} catch (e: unknown) {
			modalError = e instanceof Error ? e.message : 'Failed to reveal signing secret.';
		} finally {
			loadingSecret = false;
		}
	}

	async function rotateSecret() {
		if (secretSubId === null) return;
		modalError = null;
		copiedSecret = false;
		loadingSecret = true;
		try {
			const res = await api.post<{ signingSecret: string; previousSecretExpiresAt: string }>(
				`${BASE}/subscriptions/${secretSubId}/secret/rotate`,
				{ graceWindowHours: Number(rotateGraceHours) },
			);
			revealedSecret = res.signingSecret;
			previousSecretExpiresAt = res.previousSecretExpiresAt;
			successMessage = 'Signing secret rotated. Dual signatures will be sent during the grace window.';
			await loadSubscriptions();
		} catch (e: unknown) {
			modalError = e instanceof Error ? e.message : 'Failed to rotate signing secret.';
		} finally {
			loadingSecret = false;
		}
	}

	async function copyRevealedSecret() {
		if (!revealedSecret || typeof navigator === 'undefined' || !navigator.clipboard) return;
		await navigator.clipboard.writeText(revealedSecret);
		copiedSecret = true;
	}

	async function openDeliveryDetail(id: number) {
		showDetailModal = true;
		detailDelivery = null;
		detailAttempts = [];
		loadingDetail = true;
		try {
			const res = await api.get<{ delivery: WebhookDelivery; attempts: WebhookDeliveryAttempt[] }>(`${BASE}/deliveries/${id}`);
			detailDelivery = res.delivery;
			detailAttempts = res.attempts ?? [];
		} catch (e: unknown) {
			showDetailModal = false;
			errorMessage = e instanceof Error ? e.message : 'Failed to load delivery details.';
		} finally {
			loadingDetail = false;
		}
	}

	async function replaySingle(id: number) {
		clearAlerts();
		try {
			const res = await api.post<{ deliveryId: number }>(`${BASE}/deliveries/${id}/replay`, {});
			successMessage = `Replayed delivery #${id} as #${res.deliveryId}.`;
			await loadDeliveries();
		} catch (e: unknown) {
			errorMessage = e instanceof Error ? e.message : 'Failed to replay delivery.';
		}
	}

	async function replayBulk() {
		if (selectedDeliveryIds.length === 0) return;
		clearAlerts();
		try {
			const res = await api.post<{ replayedIds: number[]; failedIds: number[] }>(`${BASE}/deliveries/replay-bulk`, {
				deliveryIds: selectedDeliveryIds,
			});
			if (res.failedIds && res.failedIds.length > 0) {
				errorMessage = `Replayed ${res.replayedIds.length} delivery(ies), but ${res.failedIds.length} failed.`;
			} else {
				successMessage = `Replayed ${res.replayedIds.length} delivery(ies).`;
			}
			await loadDeliveries();
		} catch (e: unknown) {
			errorMessage = e instanceof Error ? e.message : 'Bulk replay failed.';
		}
	}

	function toggleAllDeliveries() {
		if (selectedDeliveryIds.length === deliveries.length) {
			selectedDeliveryIds = [];
		} else {
			selectedDeliveryIds = deliveries.map((d) => d.id);
		}
	}

	function handleWindowKeydown(event: KeyboardEvent) {
		if (event.key !== 'Escape') return;
		if (showDetailModal) {
			showDetailModal = false;
			detailDelivery = null;
			detailAttempts = [];
		} else if (showSecretModal) {
			showSecretModal = false;
			revealedSecret = null;
		} else if (showSubModal) {
			showSubModal = false;
		}
	}

	function toggleDeliverySelection(id: number) {
		if (selectedDeliveryIds.includes(id)) {
			selectedDeliveryIds = selectedDeliveryIds.filter((x) => x !== id);
		} else {
			selectedDeliveryIds = [...selectedDeliveryIds, id];
		}
	}

	function switchTab(tab: 'subscriptions' | 'deliveries' | 'dead_letter') {
		activeTab = tab;
		clearAlerts();
		if (tab === 'subscriptions') {
			loadSubscriptions();
		} else {
			deliveriesPage = 1;
			loadDeliveries();
		}
	}

	onMount(async () => {
		await Promise.all([loadEvents(), loadSubscriptions()]);
	});
</script>

<svelte:window onkeydown={handleWindowKeydown} />

<div class="space-y-6">
	<PageHeader
		title="Webhooks"
		description="Manage HMAC-SHA256 signed outbound webhook subscriptions, delivery history, and dead-letter replays."
		actions={[{ label: 'New Subscription', icon: 'plus', onclick: openCreateModal }]}
	/>

	{#if errorMessage}
		<div class="alert alert-error" role="alert">{errorMessage}</div>
	{/if}
	{#if successMessage}
		<div class="alert alert-success" role="status" aria-live="polite">{successMessage}</div>
	{/if}

	<div class="tabs tabs-bordered" role="tablist" aria-label="Webhook sections">
		<button type="button" role="tab" aria-selected={activeTab === 'subscriptions'} class="tab" class:tab-active={activeTab === 'subscriptions'} onclick={() => switchTab('subscriptions')}>
			Subscriptions ({subscriptions.length})
		</button>
		<button type="button" role="tab" aria-selected={activeTab === 'deliveries'} class="tab" class:tab-active={activeTab === 'deliveries'} onclick={() => switchTab('deliveries')}>
			Delivery History
		</button>
		<button type="button" role="tab" aria-selected={activeTab === 'dead_letter'} class="tab" class:tab-active={activeTab === 'dead_letter'} onclick={() => switchTab('dead_letter')}>
			Dead-Letter Queue
		</button>
	</div>

	{#if activeTab === 'subscriptions'}
		{#if loadingSubs}
			<p class="text-sm opacity-70">Loading subscriptions…</p>
		{:else if subscriptions.length === 0}
			<p class="text-sm opacity-70">No webhook subscriptions configured for this site yet.</p>
		{:else}
			<div class="overflow-x-auto">
				<table class="table table-sm w-full">
					<thead>
						<tr>
							<th>Name</th>
							<th>Target URL</th>
							<th>Events</th>
							<th>Status</th>
							<th>Last HTTP</th>
							<th class="text-right">Actions</th>
						</tr>
					</thead>
					<tbody>
						{#each subscriptions as sub (sub.id)}
							<tr>
								<td>
									<div class="font-medium">{sub.name}</div>
									<div class="text-xs opacity-60">Secret: <code>{sub.secretPrefix}</code></div>
								</td>
								<td class="max-w-xs truncate font-mono text-xs">{sub.targetUrl}</td>
								<td class="text-xs">{sub.eventTypes.join(', ')}</td>
								<td>
									{#if !sub.enabled}
										<span class="badge badge-ghost badge-sm">Disabled</span>
									{:else if sub.circuitOpen}
										<span class="badge badge-warning badge-sm">Circuit Open</span>
									{:else}
										<span class="badge badge-success badge-sm">Active</span>
									{/if}
								</td>
								<td class="text-xs">{sub.lastStatusCode ?? '—'}</td>
								<td class="text-right space-x-1">
									<button type="button" class="btn btn-xs" onclick={() => sendTestPing(sub)}>Test</button>
									<button type="button" class="btn btn-xs" onclick={() => openSecretModal(sub)}>Secret</button>
									<button type="button" class="btn btn-xs" onclick={() => openEditModal(sub)}>Edit</button>
									<button type="button" class="btn btn-xs btn-error btn-outline" onclick={() => deleteSubscription(sub)}>Delete</button>
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			</div>
		{/if}
	{:else}
		<div class="flex flex-wrap items-center gap-3">
			{#if activeTab === 'deliveries'}
				<select aria-label="Filter by delivery status" class="select select-bordered select-sm" bind:value={filterStatus} onchange={() => { deliveriesPage = 1; loadDeliveries(); }}>
					<option value="">All statuses</option>
					<option value="pending">Pending</option>
					<option value="delivering">Delivering</option>
					<option value="succeeded">Succeeded</option>
					<option value="retrying">Retrying</option>
					<option value="dead_letter">Dead Letter</option>
					<option value="cancelled">Cancelled</option>
				</select>
			{/if}
			<select aria-label="Filter by subscription" class="select select-bordered select-sm" bind:value={filterSubId} onchange={() => { deliveriesPage = 1; loadDeliveries(); }}>
				<option value="">All subscriptions</option>
				{#each subscriptions as sub (sub.id)}
					<option value={String(sub.id)}>{sub.name}</option>
				{/each}
			</select>
			{#if activeTab === 'dead_letter' && selectedDeliveryIds.length > 0}
				<button type="button" class="btn btn-sm btn-primary" onclick={replayBulk}>
					Replay Selected ({selectedDeliveryIds.length})
				</button>
			{/if}
		</div>

		{#if loadingDeliveries}
			<p class="text-sm opacity-70">Loading deliveries…</p>
		{:else if deliveries.length === 0}
			<p class="text-sm opacity-70">No deliveries found.</p>
		{:else}
			<div class="overflow-x-auto">
				<table class="table table-sm w-full">
					<thead>
						<tr>
							{#if activeTab === 'dead_letter'}
								<th>
									<input
										type="checkbox"
										aria-label="Select all dead-letter deliveries"
										class="checkbox checkbox-xs"
										checked={deliveries.length > 0 && selectedDeliveryIds.length === deliveries.length}
										onchange={toggleAllDeliveries}
									/>
								</th>
							{/if}
							<th>ID</th>
							<th>Event</th>
							<th>Status</th>
							<th>HTTP</th>
							<th>Attempts</th>
							<th>Created</th>
							<th class="text-right">Actions</th>
						</tr>
					</thead>
					<tbody>
						{#each deliveries as d (d.id)}
							<tr>
								{#if activeTab === 'dead_letter'}
									<td>
										<input
											type="checkbox"
											aria-label={`Select delivery #${d.id}`}
											class="checkbox checkbox-xs"
											checked={selectedDeliveryIds.includes(d.id)}
											onchange={() => toggleDeliverySelection(d.id)}
										/>
									</td>
								{/if}
								<td class="font-mono text-xs">#{d.id}</td>
								<td class="font-mono text-xs">{d.eventType}</td>
								<td><span class="badge badge-sm">{d.status}</span></td>
								<td class="text-xs">{d.lastHttpStatus ?? '—'}</td>
								<td class="text-xs">{d.attemptCount} / {d.maxAttempts}</td>
								<td class="text-xs">{new Date(d.createdAt).toLocaleString()}</td>
								<td class="text-right space-x-1">
									<button type="button" class="btn btn-xs" onclick={() => openDeliveryDetail(d.id)}>Inspect</button>
									<button type="button" class="btn btn-xs btn-primary btn-outline" onclick={() => replaySingle(d.id)}>Replay</button>
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			</div>
			<Pagination
				currentPage={deliveriesPage}
				totalPages={Math.max(1, Math.ceil(deliveriesTotal / deliveriesLimit))}
				totalItems={deliveriesTotal}
				itemsPerPage={deliveriesLimit}
				onPageChange={(p) => { deliveriesPage = p; loadDeliveries(); }}
			/>
		{/if}
	{/if}
</div>

{#if showSubModal}
	<div class="modal modal-open" role="dialog" aria-modal="true" aria-labelledby="wh-sub-modal-title">
		<form class="modal-box max-w-2xl space-y-4" onsubmit={saveSubscription}>
			<h3 id="wh-sub-modal-title" class="text-lg font-bold">{editingSubId === null ? 'New Webhook Subscription' : 'Edit Webhook Subscription'}</h3>
			{#if modalError}
				<div class="alert alert-error text-xs" role="alert">{modalError}</div>
			{/if}
			<div class="form-control">
				<label class="label" for="wh-name"><span class="label-text">Name</span></label>
				<input id="wh-name" class="input input-bordered input-sm" bind:value={formName} required />
			</div>
			<div class="form-control">
				<label class="label" for="wh-url"><span class="label-text">Target URL (HTTPS)</span></label>
				<input id="wh-url" class="input input-bordered input-sm font-mono" bind:value={formTargetUrl} required />
			</div>
			<div class="form-control">
				<label class="label" for="wh-desc"><span class="label-text">Description</span></label>
				<input id="wh-desc" class="input input-bordered input-sm" bind:value={formDescription} />
			</div>
			<div class="grid grid-cols-2 gap-3">
				<div class="form-control">
					<label class="label" for="wh-retries"><span class="label-text">Max Retries (0-10)</span></label>
					<input id="wh-retries" type="number" min="0" max="10" class="input input-bordered input-sm" bind:value={formMaxRetries} />
				</div>
				<div class="form-control">
					<label class="label" for="wh-timeout"><span class="label-text">Timeout Seconds (1-30)</span></label>
					<input id="wh-timeout" type="number" min="1" max="30" class="input input-bordered input-sm" bind:value={formTimeoutSeconds} />
				</div>
			</div>
			<div class="form-control">
				<span class="label-text font-medium mb-1">Subscribed Events</span>
				<div class="max-h-48 overflow-y-auto border rounded p-2 space-y-2">
					<label class="flex items-center gap-2 text-xs font-semibold">
						<input type="checkbox" class="checkbox checkbox-xs" checked={formEventTypes.includes('*')} onchange={() => toggleEventPattern('*')} />
						<span>All Events (<code>*</code>)</span>
					</label>
					{#each Object.entries(eventCategories) as [category, events]}
						<div class="pt-1 border-t">
							<div class="text-xs font-semibold uppercase opacity-70 mb-1">{category}</div>
							<div class="grid grid-cols-2 gap-1">
								{#each events as ev (ev.eventKey)}
									<label class="flex items-center gap-2 text-xs">
										<input
											type="checkbox"
											class="checkbox checkbox-xs"
											checked={formEventTypes.includes(ev.eventKey)}
											onchange={() => toggleEventPattern(ev.eventKey)}
										/>
										<span><code>{ev.eventKey}</code></span>
									</label>
								{/each}
							</div>
						</div>
					{/each}
				</div>
			</div>
			<div class="form-control">
				<label class="label" for="wh-headers"><span class="label-text">Custom Headers (JSON)</span></label>
				<textarea id="wh-headers" class="textarea textarea-bordered font-mono text-xs" rows="3" bind:value={formCustomHeadersJson}></textarea>
			</div>
			<label class="flex items-center gap-2 text-sm">
				<input type="checkbox" class="checkbox checkbox-sm" bind:checked={formEnabled} />
				<span>Enabled</span>
			</label>
			<div class="modal-action">
				<button type="button" class="btn btn-ghost btn-sm" onclick={() => { showSubModal = false; }}>Cancel</button>
				<button type="submit" class="btn btn-primary btn-sm" disabled={savingSub}>
					{savingSub ? 'Saving…' : 'Save'}
				</button>
			</div>
		</form>
	</div>
{/if}

{#if showSecretModal}
	<div class="modal modal-open" role="dialog" aria-modal="true" aria-labelledby="wh-secret-modal-title">
		<div class="modal-box space-y-4">
			<h3 id="wh-secret-modal-title" class="text-lg font-bold">Signing Secret — {secretSubName}</h3>
			{#if modalError}
				<div class="alert alert-error text-xs" role="alert">{modalError}</div>
			{/if}
			<p class="text-xs opacity-70">
				Secrets are encrypted at rest via <code>SecretsApi</code>. Revealing or rotating requires recent Sudo Mode authentication.
			</p>
			{#if revealedSecret}
				<div class="p-3 bg-base-200 rounded font-mono text-xs break-all select-all">{revealedSecret}</div>
				<button type="button" class="btn btn-xs btn-outline" onclick={copyRevealedSecret}>
					{copiedSecret ? 'Copied!' : 'Copy Secret'}
				</button>
			{/if}
			{#if previousSecretExpiresAt}
				<p class="text-xs text-warning">Dual-signature rotation active until {new Date(previousSecretExpiresAt).toLocaleString()}.</p>
			{/if}
			<div class="flex items-center gap-2">
				<button type="button" class="btn btn-sm" disabled={loadingSecret} onclick={revealSecret}>Reveal Current Secret</button>
			</div>
			<div class="divider">Rotate Secret</div>
			<div class="flex items-end gap-2">
				<div class="form-control flex-1">
					<label class="label" for="wh-grace"><span class="label-text text-xs">Grace Window (hours, 1-72)</span></label>
					<input id="wh-grace" type="number" min="1" max="72" class="input input-bordered input-sm" bind:value={rotateGraceHours} />
				</div>
				<button type="button" class="btn btn-warning btn-sm" disabled={loadingSecret} onclick={rotateSecret}>Rotate Secret</button>
			</div>
			<div class="modal-action">
				<button type="button" class="btn btn-ghost btn-sm" onclick={() => { showSecretModal = false; revealedSecret = null; }}>Close</button>
			</div>
		</div>
	</div>
{/if}

{#if showDetailModal}
	<div class="modal modal-open" role="dialog" aria-modal="true" aria-labelledby="wh-detail-modal-title">
		<div class="modal-box max-w-3xl space-y-4">
			{#if loadingDetail || !detailDelivery}
				<h3 id="wh-detail-modal-title" class="text-lg font-bold">Loading delivery details…</h3>
			{:else}
				<h3 id="wh-detail-modal-title" class="text-lg font-bold">Delivery #{detailDelivery.id} — <code>{detailDelivery.eventType}</code></h3>
				<div class="text-xs space-y-1">
					<div>UUID: <code>{detailDelivery.deliveryUuid}</code></div>
					<div>Status: <span class="badge badge-sm">{detailDelivery.status}</span></div>
				</div>
				{#if detailDelivery.payloadJson}
					<div>
						<div class="text-xs font-semibold mb-1">Payload JSON</div>
						<pre class="p-2 bg-base-200 rounded text-xs overflow-x-auto max-h-48">{detailDelivery.payloadJson}</pre>
					</div>
				{/if}
				<div>
					<div class="text-xs font-semibold mb-1">Attempts ({detailAttempts.length})</div>
					{#if detailAttempts.length === 0}
						<p class="text-xs opacity-70">No attempts recorded yet.</p>
					{:else}
						<div class="space-y-2 max-h-60 overflow-y-auto">
							{#each detailAttempts as a (a.id)}
								<div class="p-2 border rounded text-xs space-y-1">
									<div class="flex justify-between font-semibold">
										<span>Attempt #{a.attemptNumber} — HTTP {a.httpStatus ?? 'ERR'} ({a.durationMs} ms)</span>
										<span>{new Date(a.attemptedAt).toLocaleString()}</span>
									</div>
									{#if a.errorMessage}
										<div class="text-error">{a.errorMessage}</div>
									{/if}
									{#if a.responseBodyExcerpt}
										<pre class="p-1 bg-base-200 rounded overflow-x-auto max-h-24">{a.responseBodyExcerpt}</pre>
									{/if}
								</div>
							{/each}
						</div>
					{/if}
				</div>
			{/if}
			<div class="modal-action">
				<button type="button" class="btn btn-ghost btn-sm" onclick={() => { showDetailModal = false; detailDelivery = null; detailAttempts = []; }}>Close</button>
			</div>
		</div>
	</div>
{/if}
