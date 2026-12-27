<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	type TabKey = 'directories' | 'profiles' | 'moderation' | 'tokens';

	const TABS: Array<{ key: TabKey; label: string }> = [
		{ key: 'directories', label: 'Directories' },
		{ key: 'profiles', label: 'Submission Profiles' },
		{ key: 'moderation', label: 'Moderation Queue' },
		{ key: 'tokens', label: 'Owner-Edit Tokens' },
	];

	let activeTab = $state<TabKey>('directories');
	let directories = $state<any[]>([]);
	let profiles = $state<any[]>([]);
	let moderationItems = $state<any[]>([]);
	let tokens = $state<any[]>([]);
	let statusMessage = $state('');
	let errorMessage = $state('');
	let loading = $state(false);
	let busyAction = $state(false);

	let confirmRevokeId = $state<number | null>(null);
	let confirmRejectId = $state<number | null>(null);

	let newDir = $state({ slug: '', title: '', contentTypeSlug: '' });
	let newProfile = $state({
		slug: '',
		title: '',
		formId: 0,
		contentTypeSlug: '',
		editPolicy: 'remoderate',
		initialWorkflowTransition: 'submit_for_review',
		ownerEditEnabled: true,
		anonymousUploadsEnabled: false,
	});

	async function loadTab(tab: TabKey, options: { preserveStatus?: boolean } = {}): Promise<void> {
		activeTab = tab;
		loading = true;
		errorMessage = '';
		if (!options.preserveStatus) {
			statusMessage = '';
		}
		confirmRevokeId = null;
		confirmRejectId = null;
		try {
			if (tab === 'directories') {
				const res = await api.get<{ directories?: any[] }>('/admin/directory/directories');
				directories = res.directories ?? [];
			} else if (tab === 'profiles') {
				const res = await api.get<{ profiles?: any[] }>('/admin/directory/profiles');
				profiles = res.profiles ?? [];
			} else if (tab === 'moderation') {
				const res = await api.get<{ items?: any[] }>('/admin/directory/moderation');
				moderationItems = res.items ?? [];
			} else {
				const res = await api.get<{ tokens?: any[] }>('/admin/directory/tokens');
				tokens = res.tokens ?? [];
			}
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Unable to load directory data.';
		} finally {
			loading = false;
		}
	}

	function handleTabKeydown(e: KeyboardEvent, index: number): void {
		let next = index;
		if (e.key === 'ArrowRight') next = (index + 1) % TABS.length;
		else if (e.key === 'ArrowLeft') next = (index - 1 + TABS.length) % TABS.length;
		else if (e.key === 'Home') next = 0;
		else if (e.key === 'End') next = TABS.length - 1;
		else return;
		e.preventDefault();
		const target = TABS[next];
		void loadTab(target.key);
		document.getElementById(`dir-tab-${target.key}`)?.focus();
	}

	async function saveDirectory(): Promise<void> {
		errorMessage = '';
		statusMessage = '';
		busyAction = true;
		try {
			const slug = newDir.slug;
			await api.post('/admin/directory/directories', newDir);
			statusMessage = `Saved directory "${slug}".`;
			newDir = { slug: '', title: '', contentTypeSlug: '' };
			await loadTab('directories', { preserveStatus: true });
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to save directory.';
		} finally {
			busyAction = false;
		}
	}

	async function saveProfile(): Promise<void> {
		errorMessage = '';
		statusMessage = '';
		busyAction = true;
		try {
			const slug = newProfile.slug;
			await api.post('/admin/directory/profiles', {
				...newProfile,
				formId: Number(newProfile.formId),
			});
			statusMessage = `Saved submission profile "${slug}".`;
			await loadTab('profiles', { preserveStatus: true });
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to save submission profile.';
		} finally {
			busyAction = false;
		}
	}

	async function moderatePendingEdit(linkId: number, action: 'approve-edit' | 'reject-edit'): Promise<void> {
		errorMessage = '';
		statusMessage = '';
		busyAction = true;
		try {
			await api.post(`/admin/directory/moderation/${linkId}/${action}`, {});
			statusMessage = action === 'approve-edit' ? 'Pending owner edit approved and applied.' : 'Pending owner edit rejected.';
			confirmRejectId = null;
			await loadTab('moderation', { preserveStatus: true });
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to process pending edit.';
		} finally {
			busyAction = false;
		}
	}

	async function revokeToken(id: number): Promise<void> {
		errorMessage = '';
		statusMessage = '';
		busyAction = true;
		try {
			await api.post(`/admin/directory/tokens/${id}/revoke`, {});
			statusMessage = `Token #${id} revoked.`;
			confirmRevokeId = null;
			await loadTab('tokens', { preserveStatus: true });
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to revoke token.';
		} finally {
			busyAction = false;
		}
	}

	onMount(() => {
		const hash = typeof window !== 'undefined' ? window.location.hash : '';
		const match = /[?&]tab=(directories|profiles|moderation|tokens)/.exec(hash);
		const initialTab = (match ? match[1] : 'directories') as TabKey;
		void loadTab(initialTab);
	});
</script>

<section class="p-6 space-y-6" aria-label="Directory Builder and Content Intake" aria-busy={loading || busyAction}>
	<header class="space-y-4">
		<div class="flex flex-wrap items-center justify-between gap-4">
			<div>
				<h1 class="text-xl font-semibold">Directory Builder &amp; Content Intake</h1>
				<p class="text-sm text-muted">Manage faceted directories, Content Intake profiles, staged-edit moderation, and signed owner-edit tokens.</p>
			</div>
		</div>
		<div role="tablist" aria-label="Directory sections" class="flex flex-wrap gap-2 border-b border-border">
			{#each TABS as tab, index (tab.key)}
				<button
					id={`dir-tab-${tab.key}`}
					type="button"
					role="tab"
					class="admin-tab {activeTab === tab.key ? 'active' : ''}"
					aria-selected={activeTab === tab.key}
					aria-controls={`dir-panel-${tab.key}`}
					tabindex={activeTab === tab.key ? 0 : -1}
					onclick={() => loadTab(tab.key)}
					onkeydown={(e) => handleTabKeydown(e, index)}
				>
					{tab.label}
				</button>
			{/each}
		</div>
	</header>

	<p role="status" aria-live="polite" class="text-sm text-success {statusMessage ? '' : 'sr-only'}">{statusMessage}</p>
	<p role="alert" aria-live="assertive" class="text-sm text-danger {errorMessage ? '' : 'sr-only'}">{errorMessage}</p>

	<div
		id={`dir-panel-${activeTab}`}
		role="tabpanel"
		aria-labelledby={`dir-tab-${activeTab}`}
		class="space-y-6"
	>
		{#if loading}
			<p class="text-sm text-muted">Loading…</p>
		{:else if activeTab === 'directories'}
			<form class="admin-card p-4 grid gap-4 md:grid-cols-4 items-end" onsubmit={(e) => { e.preventDefault(); void saveDirectory(); }}>
				<div>
					<label for="dir-slug" class="block text-xs mb-1">Directory Slug</label>
					<input id="dir-slug" class="admin-input w-full" type="text" placeholder="e.g. business-directory" bind:value={newDir.slug} required />
				</div>
				<div>
					<label for="dir-title" class="block text-xs mb-1">Title</label>
					<input id="dir-title" class="admin-input w-full" type="text" placeholder="Business Directory" bind:value={newDir.title} required />
				</div>
				<div>
					<label for="dir-ct" class="block text-xs mb-1">Content Type Slug</label>
					<input id="dir-ct" class="admin-input w-full" type="text" placeholder="e.g. business" bind:value={newDir.contentTypeSlug} required />
				</div>
				<div>
					<button type="submit" class="admin-btn admin-btn-primary w-full" disabled={busyAction}>Save Directory</button>
				</div>
			</form>
			{#if directories.length === 0}
				<p class="admin-card p-6 text-sm text-muted">No directories configured yet. Create one above to get started.</p>
			{:else}
				<div class="overflow-x-auto admin-card">
					<table class="admin-table w-full">
						<thead>
							<tr>
								<th scope="col">Title</th>
								<th scope="col">Slug</th>
								<th scope="col">Content Type</th>
								<th scope="col">Status</th>
							</tr>
						</thead>
						<tbody>
							{#each directories as d (d.id)}
								<tr>
									<td>{d.title}</td>
									<td><code>{d.slug}</code></td>
									<td><code>{d.contentTypeSlug}</code></td>
									<td>
										<span class="admin-badge {d.enabled ? 'admin-badge-primary' : ''}">{d.enabled ? 'Enabled' : 'Disabled'}</span>
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}
		{:else if activeTab === 'profiles'}
			<form class="admin-card p-4 grid gap-4 md:grid-cols-3 items-end" onsubmit={(e) => { e.preventDefault(); void saveProfile(); }}>
				<div>
					<label for="prof-slug" class="block text-xs mb-1">Profile Slug</label>
					<input id="prof-slug" class="admin-input w-full" type="text" placeholder="e.g. job-intake" bind:value={newProfile.slug} required />
				</div>
				<div>
					<label for="prof-title" class="block text-xs mb-1">Profile Title</label>
					<input id="prof-title" class="admin-input w-full" type="text" placeholder="Job Board Intake" bind:value={newProfile.title} required />
				</div>
				<div>
					<label for="prof-form-id" class="block text-xs mb-1">Content Intake Form ID</label>
					<input id="prof-form-id" class="admin-input w-full" type="number" min="1" bind:value={newProfile.formId} required />
				</div>
				<div>
					<label for="prof-ct" class="block text-xs mb-1">Target Content Type Slug</label>
					<input id="prof-ct" class="admin-input w-full" type="text" placeholder="e.g. job_listing" bind:value={newProfile.contentTypeSlug} required />
				</div>
				<div>
					<label for="prof-policy" class="block text-xs mb-1">Post-Publication Edit Policy</label>
					<select id="prof-policy" class="admin-input w-full" bind:value={newProfile.editPolicy}>
						<option value="remoderate">Re-moderate (stage edits until approved)</option>
						<option value="live_update">Live update (apply immediately)</option>
						<option value="draft_only">Draft only (lock after publish)</option>
					</select>
				</div>
				<div class="flex flex-col gap-2">
					<label class="text-xs flex items-center gap-2"><input type="checkbox" bind:checked={newProfile.ownerEditEnabled} /> Issue owner-edit tokens</label>
					<label class="text-xs flex items-center gap-2"><input type="checkbox" bind:checked={newProfile.anonymousUploadsEnabled} /> Allow anonymous uploads</label>
				</div>
				<div>
					<button type="submit" class="admin-btn admin-btn-primary" disabled={busyAction}>Save Submission Profile</button>
				</div>
			</form>
			{#if profiles.length === 0}
				<p class="admin-card p-6 text-sm text-muted">No Content Intake submission profiles yet.</p>
			{:else}
				<div class="overflow-x-auto admin-card">
					<table class="admin-table w-full">
						<thead>
							<tr>
								<th scope="col">Title</th>
								<th scope="col">Slug</th>
								<th scope="col">Form ID</th>
								<th scope="col">Content Type</th>
								<th scope="col">Edit Policy</th>
							</tr>
						</thead>
						<tbody>
							{#each profiles as p (p.id)}
								<tr>
									<td>{p.title}</td>
									<td><code>{p.slug}</code></td>
									<td>#{p.formId}</td>
									<td><code>{p.contentTypeSlug}</code></td>
									<td><span class="admin-badge admin-badge-accent">{p.editPolicy}</span></td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}
		{:else if activeTab === 'moderation'}
			{#if moderationItems.length === 0}
				<p class="admin-card p-6 text-sm text-muted">No directory submissions awaiting moderation.</p>
			{:else}
				<div class="overflow-x-auto admin-card">
					<table class="admin-table w-full">
						<thead>
							<tr>
								<th scope="col">Link</th>
								<th scope="col">Entry</th>
								<th scope="col">Submission</th>
								<th scope="col">Pending Edit</th>
								<th scope="col">Actions</th>
							</tr>
						</thead>
						<tbody>
							{#each moderationItems as item (item.id)}
								<tr>
									<td>#{item.id}</td>
									<td>#{item.entryId}</td>
									<td>{item.formSubmissionId ? `#${item.formSubmissionId}` : '—'}</td>
									<td>
										{#if item.hasPendingEdit}
											<code class="text-xs">{JSON.stringify(item.pendingEditPayload)}</code>
										{:else}
											<span class="text-muted text-xs">None</span>
										{/if}
									</td>
									<td class="space-x-2">
										{#if item.hasPendingEdit}
											<button
												type="button"
												class="admin-btn admin-btn-primary"
												aria-label={`Approve and apply pending edit for entry #${item.entryId}`}
												disabled={busyAction}
												onclick={() => moderatePendingEdit(item.id, 'approve-edit')}
											>
												Approve &amp; Apply
											</button>
											{#if confirmRejectId === item.id}
												<button
													type="button"
													class="admin-btn admin-btn-danger"
													aria-label={`Confirm reject pending edit for entry #${item.entryId}`}
													disabled={busyAction}
													onclick={() => moderatePendingEdit(item.id, 'reject-edit')}
												>
													Confirm Reject
												</button>
												<button type="button" class="admin-btn admin-btn-secondary" onclick={() => (confirmRejectId = null)}>Cancel</button>
											{:else}
												<button
													type="button"
													class="admin-btn admin-btn-secondary"
													aria-label={`Reject pending edit for entry #${item.entryId}`}
													disabled={busyAction}
													onclick={() => (confirmRejectId = item.id)}
												>
													Reject
												</button>
											{/if}
										{/if}
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}
		{:else if tokens.length === 0}
			<p class="admin-card p-6 text-sm text-muted">No owner-edit tokens have been issued yet.</p>
		{:else}
			<div class="overflow-x-auto admin-card">
				<table class="admin-table w-full">
					<thead>
						<tr>
							<th scope="col">ID</th>
							<th scope="col">Token Prefix</th>
							<th scope="col">Entry</th>
							<th scope="col">Uses</th>
							<th scope="col">Expires</th>
							<th scope="col">Status</th>
							<th scope="col">Actions</th>
						</tr>
					</thead>
					<tbody>
						{#each tokens as t (t.id)}
							<tr>
								<td>#{t.id}</td>
								<td><code>{t.tokenIdPrefix ?? '—'}</code></td>
								<td>#{t.entryId}</td>
								<td>{t.useCount}{t.maxUses ? ` / ${t.maxUses}` : ''}</td>
								<td>{t.expiresAt}</td>
								<td><span class="admin-badge {t.revokedAt ? '' : 'admin-badge-primary'}">{t.revokedAt ? 'Revoked' : 'Active'}</span></td>
								<td>
									{#if !t.revokedAt}
										{#if confirmRevokeId === t.id}
											<button
												type="button"
												class="admin-btn admin-btn-danger"
												aria-label={`Confirm revoke token #${t.id} for entry #${t.entryId}`}
												disabled={busyAction}
												onclick={() => revokeToken(t.id)}
											>
												Confirm Revoke
											</button>
											<button type="button" class="admin-btn admin-btn-secondary" onclick={() => (confirmRevokeId = null)}>Cancel</button>
										{:else}
											<button
												type="button"
												class="admin-btn admin-btn-secondary"
												aria-label={`Revoke token #${t.id} for entry #${t.entryId}`}
												disabled={busyAction}
												onclick={() => (confirmRevokeId = t.id)}
											>
												Revoke
											</button>
										{/if}
									{/if}
								</td>
							</tr>
						{/each}
					</tbody>
				</table>
			</div>
		{/if}
	</div>
</section>
