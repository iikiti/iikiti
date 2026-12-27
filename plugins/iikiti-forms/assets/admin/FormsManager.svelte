<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import { ImpactGraphModal } from '@iikiti/ui';
	import FormEditor from './FormEditor.svelte';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	type Submission = {
		id: number;
		formSlug: string;
		status: string;
		payload: Record<string, unknown>;
		metaJson?: { directoryLink?: { entryId?: number; contentTypeSlug?: string; publishState?: string; profileSlug?: string } };
		spamScore: number;
		spamSignals: Array<{ layer?: string; code?: string; detail?: string; score?: number }>;
		createdAt: string;
	};

	type SpamLayer = {
		key: string;
		priority: number;
		label: string;
		description: string;
		isRemote: boolean;
		pluginSlug: string | null;
		configured: boolean;
	};

	type SpamIdentifier = {
		id: number;
		kind: 'email' | 'phone';
		maskedHint: string | null;
		source: 'submission' | 'manual';
		hitCount: number;
		linkedSubmissions: number;
		lastMatchedAt: string | null;
		createdAt: string;
	};

	type SpamSettings = {
		spamThreshold: number;
		defaultPhrasesEnabled: boolean;
		knownSpammerCheckEnabled: boolean;
		linkCheckEnabled: boolean;
		maxLinks: number;
		blockedKeywords: string[];
		allowedKeywords: string[];
	};

	let activeTab = $state<'inbox' | 'content_intake' | 'spam' | 'settings' | 'forms'>('inbox');
	let formModeFilter = $state<'all' | 'standard' | 'content_intake'>('all');
	let formsList = $state<any[]>([]);
	let editingFormId = $state<number | null>(null);
	let inspectingForm = $state<{ id: number; title: string } | null>(null);
	let submissions = $state<Submission[]>([]);
	let loadingSubmissions = $state(false);
	let statusMessage = $state('');
	let errorMessage = $state('');

	let settings = $state<SpamSettings>({
		spamThreshold: 50,
		defaultPhrasesEnabled: true,
		knownSpammerCheckEnabled: true,
		linkCheckEnabled: true,
		maxLinks: 3,
		blockedKeywords: [],
		allowedKeywords: [],
	});
	let blockedKeywordsText = $state('');
	let allowedKeywordsText = $state('');
	let layers = $state<SpamLayer[]>([]);
	let identifiers = $state<SpamIdentifier[]>([]);
	let newIdentifierKind = $state<'email' | 'phone'>('email');
	let newIdentifierValue = $state('');
	let savingSettings = $state(false);

	async function loadSubmissions(statusFilter: 'inbox' | 'spam'): Promise<void> {
		loadingSubmissions = true;
		errorMessage = '';
		try {
			const query = statusFilter === 'spam' ? '?status=spam&limit=50' : '?excludeStatus=spam&limit=50';
			const data = await api.get<{ submissions?: Submission[] }>(`/api/admin/plugins/iikiti-forms/submissions${query}`);
			submissions = Array.isArray(data.submissions) ? data.submissions : [];
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Unable to load submissions.';
		} finally {
			loadingSubmissions = false;
		}
	}

	async function setSubmissionStatus(id: number, status: 'spam' | 'read'): Promise<void> {
		errorMessage = '';
		statusMessage = '';
		try {
			await api.patch(`/api/admin/plugins/iikiti-forms/submissions/${id}/status`, { status });
			statusMessage = status === 'spam' ? `Submission #${id} marked as spam.` : `Submission #${id} marked as not spam.`;
			await loadSubmissions(activeTab === 'spam' ? 'spam' : 'inbox');
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to update submission status.';
		}
	}

	async function deleteSubmission(id: number): Promise<void> {
		errorMessage = '';
		try {
			await api.delete(`/api/admin/plugins/iikiti-forms/submissions/${id}`);
			statusMessage = `Submission #${id} deleted.`;
			await loadSubmissions(activeTab === 'spam' ? 'spam' : 'inbox');
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to delete submission.';
		}
	}

	async function loadSpamSettings(): Promise<void> {
		errorMessage = '';
		try {
			const [settingsData, idsData] = await Promise.all([
				api.get<{ settings?: Partial<SpamSettings>; layers?: SpamLayer[] }>('/api/admin/plugins/iikiti-forms/spam/settings'),
				api.get<{ identifiers?: SpamIdentifier[] }>('/api/admin/plugins/iikiti-forms/spam/identifiers?limit=50'),
			]);
			if (settingsData.settings) {
				settings = { ...settings, ...settingsData.settings };
				blockedKeywordsText = (settings.blockedKeywords ?? []).join('\n');
				allowedKeywordsText = (settings.allowedKeywords ?? []).join('\n');
			}
			layers = Array.isArray(settingsData.layers) ? settingsData.layers : [];
			identifiers = Array.isArray(idsData.identifiers) ? idsData.identifiers : [];
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Unable to load spam settings (requires Site Manager access).';
		}
	}

	async function saveSpamSettings(): Promise<void> {
		savingSettings = true;
		errorMessage = '';
		statusMessage = '';
		try {
			const payload = {
				...settings,
				blockedKeywords: blockedKeywordsText.split('\n').map((s) => s.trim()).filter(Boolean),
				allowedKeywords: allowedKeywordsText.split('\n').map((s) => s.trim()).filter(Boolean),
			};
			const data = await api.put<{ settings?: Partial<SpamSettings> }>('/api/admin/plugins/iikiti-forms/spam/settings', payload);
			if (data.settings) {
				settings = { ...settings, ...data.settings };
				blockedKeywordsText = (settings.blockedKeywords ?? []).join('\n');
				allowedKeywordsText = (settings.allowedKeywords ?? []).join('\n');
			}
			statusMessage = 'Spam settings saved.';
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to save spam settings.';
		} finally {
			savingSettings = false;
		}
	}

	async function addManualIdentifier(): Promise<void> {
		if (!newIdentifierValue.trim()) return;
		errorMessage = '';
		statusMessage = '';
		try {
			const data = await api.post<{ identifier?: { kind?: string } }>('/api/admin/plugins/iikiti-forms/spam/identifiers', {
				kind: newIdentifierKind,
				value: newIdentifierValue.trim(),
			});
			newIdentifierValue = '';
			statusMessage = `Added ${data.identifier?.kind ?? newIdentifierKind} spam identifier.`;
			await loadSpamSettings();
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to add spam identifier.';
		}
	}

	async function deleteIdentifier(id: number): Promise<void> {
		errorMessage = '';
		try {
			await api.delete(`/api/admin/plugins/iikiti-forms/spam/identifiers/${id}`);
			identifiers = identifiers.filter((i) => i.id !== id);
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Failed to remove spam identifier.';
		}
	}

	async function loadFormsList(): Promise<void> {
		errorMessage = '';
		try {
			const data = await api.get<{ forms?: any[] }>('/api/admin/plugins/iikiti-forms/forms');
			formsList = Array.isArray(data.forms) ? data.forms : [];
		} catch (e) {
			errorMessage = e instanceof Error ? e.message : 'Unable to load forms.';
		}
	}

	function selectTab(tab: 'inbox' | 'content_intake' | 'spam' | 'settings' | 'forms'): void {
		activeTab = tab;
		statusMessage = '';
		errorMessage = '';
		if (tab === 'inbox' || tab === 'content_intake' || tab === 'spam') {
			void loadSubmissions(tab === 'spam' ? 'spam' : 'inbox');
		} else if (tab === 'settings') {
			void loadSpamSettings();
		} else if (tab === 'forms') {
			editingFormId = null;
			void loadFormsList();
		}
	}

	const visibleSubmissions = $derived(
		activeTab === 'content_intake'
			? submissions.filter((s) => Boolean(s.metaJson?.directoryLink?.entryId))
			: activeTab === 'inbox'
				? submissions.filter((s) => !s.metaJson?.directoryLink?.entryId)
				: submissions,
	);

	const visibleForms = $derived(
		formModeFilter === 'all'
			? formsList
			: formsList.filter((f) => (f.submissionMode ?? 'standard') === formModeFilter),
	);

	onMount(() => {
		void loadSubmissions('inbox');
	});
</script>

<section class="iikiti-forms-admin" aria-label="Forms and Submissions Inbox">
	<header class="iikiti-forms-admin__header">
		<h1>Forms &amp; Submissions Inbox</h1>
		<nav aria-label="Forms sections">
			<button type="button" class="admin-tab {activeTab === 'inbox' ? 'active' : ''}" aria-pressed={activeTab === 'inbox'} onclick={() => selectTab('inbox')}>Inbox</button>
			<button type="button" class="admin-tab {activeTab === 'content_intake' ? 'active' : ''}" aria-pressed={activeTab === 'content_intake'} onclick={() => selectTab('content_intake')}>Content Intake</button>
			<button type="button" class="admin-tab {activeTab === 'spam' ? 'active' : ''}" aria-pressed={activeTab === 'spam'} onclick={() => selectTab('spam')}>Spam Queue</button>
			<button type="button" aria-pressed={activeTab === 'settings'} onclick={() => selectTab('settings')}>Spam Settings</button>
			<button type="button" aria-pressed={activeTab === 'forms'} onclick={() => selectTab('forms')}>Forms Manager</button>
		</nav>
	</header>

	{#if statusMessage}
		<p role="status">{statusMessage}</p>
	{/if}
	{#if errorMessage}
		<p role="alert">{errorMessage}</p>
	{/if}

	{#if activeTab === 'inbox' || activeTab === 'content_intake' || activeTab === 'spam'}
		{#if loadingSubmissions}
			<p>Loading submissions...</p>
		{:else if visibleSubmissions.length === 0}
			<p>{activeTab === 'spam' ? 'No spam submissions.' : activeTab === 'content_intake' ? 'No content intake submissions.' : 'No submissions in inbox.'}</p>
		{:else}
			<table>
				<thead>
					<tr>
						<th>ID</th>
						<th>Form</th>
						{#if activeTab === 'content_intake'}
							<th>Content Entry</th>
							<th>Workflow</th>
						{/if}
						<th>Status</th>
						<th>Spam Score</th>
						<th>Payload</th>
						<th>Actions</th>
					</tr>
				</thead>
				<tbody>
					{#each visibleSubmissions as sub (sub.id)}
						<tr>
							<td>#{sub.id}</td>
							<td>{sub.formSlug}</td>
							{#if activeTab === 'content_intake'}
								<td>#{sub.metaJson?.directoryLink?.entryId ?? '—'} ({sub.metaJson?.directoryLink?.contentTypeSlug ?? 'content'})</td>
								<td>{sub.metaJson?.directoryLink?.publishState ?? 'draft'}</td>
							{/if}
							<td>{sub.status}</td>
							<td>
								{sub.spamScore}
								{#if sub.spamSignals.length > 0}
									<small>({sub.spamSignals.map((s) => s.code || s.layer).join(', ')})</small>
								{/if}
							</td>
							<td><code>{JSON.stringify(sub.payload)}</code></td>
							<td>
								{#if activeTab === 'content_intake'}
									<a class="admin-btn admin-btn-secondary" href="#/directory?tab=moderation">Moderate</a>
								{:else if activeTab === 'inbox'}
									<button type="button" onclick={() => setSubmissionStatus(sub.id, 'spam')}>Mark as Spam</button>
								{:else}
									<button type="button" onclick={() => setSubmissionStatus(sub.id, 'read')}>Not Spam</button>
									<button type="button" onclick={() => deleteSubmission(sub.id)}>Delete</button>
								{/if}
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		{/if}
	{:else if activeTab === 'settings'}
		<div class="iikiti-forms-spam-settings">
			<h2>Site-Wide Spam Protection</h2>
			<label>
				<input type="checkbox" bind:checked={settings.defaultPhrasesEnabled} />
				Enable curated common spam phrases
			</label>
			<label>
				<input type="checkbox" bind:checked={settings.knownSpammerCheckEnabled} />
				Match emails &amp; phone numbers from previous spam entries
			</label>
			<label>
				<input type="checkbox" bind:checked={settings.linkCheckEnabled} />
				Flag excessive links
			</label>
			<label>
				Maximum allowed links
				<input type="number" min="0" max="50" bind:value={settings.maxLinks} />
			</label>
			<label>
				Spam score threshold
				<input type="number" min="1" max="500" bind:value={settings.spamThreshold} />
			</label>
			<label>
				Custom blocked phrases (one per line)
				<textarea rows="4" bind:value={blockedKeywordsText}></textarea>
			</label>
			<label>
				Allowed phrase exceptions (one per line)
				<textarea rows="3" bind:value={allowedKeywordsText}></textarea>
			</label>
			<button type="button" disabled={savingSettings} onclick={saveSpamSettings}>
				{savingSettings ? 'Saving...' : 'Save Spam Settings'}
			</button>

			<h2>Registered Spam Layers</h2>
			<table>
				<thead>
					<tr>
						<th>Priority</th>
						<th>Layer</th>
						<th>Type</th>
						<th>Plugin</th>
						<th>Status</th>
					</tr>
				</thead>
				<tbody>
					{#each layers as layer (layer.key)}
						<tr>
							<td>{layer.priority}</td>
							<td><strong>{layer.label}</strong><br /><small>{layer.description}</small></td>
							<td>{layer.isRemote ? 'Remote' : 'Local'}</td>
							<td>{layer.pluginSlug ?? 'core'}</td>
							<td>{layer.configured ? 'Active' : 'Not Configured'}</td>
						</tr>
					{/each}
				</tbody>
			</table>

			<h2>Known Spam Emails &amp; Phones</h2>
			<div>
				<select bind:value={newIdentifierKind} aria-label="Identifier type">
					<option value="email">Email</option>
					<option value="phone">Phone</option>
				</select>
				<input type="text" aria-label="Email or phone to block" bind:value={newIdentifierValue} placeholder="Enter email or phone to block" />
				<button type="button" onclick={addManualIdentifier}>Add</button>
			</div>
			<table>
				<thead>
					<tr>
						<th>Type</th>
						<th>Masked Value</th>
						<th>Source</th>
						<th>Hits</th>
						<th>Actions</th>
					</tr>
				</thead>
				<tbody>
					{#each identifiers as item (item.id)}
						<tr>
							<td>{item.kind}</td>
							<td>{item.maskedHint ?? '***'}</td>
							<td>{item.source}</td>
							<td>{item.hitCount}</td>
							<td><button type="button" onclick={() => deleteIdentifier(item.id)}>Remove</button></td>
						</tr>
					{/each}
				</tbody>
			</table>
		</div>
	{:else}
		{#if editingFormId !== null}
			<FormEditor {api} formId={editingFormId} onClose={() => { editingFormId = null; void loadFormsList(); }} />
		{:else}
			<div role="group" aria-label="Filter forms by submission mode" class="iikiti-forms-mode-filters">
				<button type="button" aria-pressed={formModeFilter === 'all'} onclick={() => (formModeFilter = 'all')}>All</button>
				<button type="button" aria-pressed={formModeFilter === 'standard'} onclick={() => (formModeFilter = 'standard')}>Standard Forms</button>
				<button type="button" aria-pressed={formModeFilter === 'content_intake'} onclick={() => (formModeFilter = 'content_intake')}>Content Intake</button>
			</div>
			<table>
				<thead>
					<tr><th>Title</th><th>Slug</th><th>Mode</th><th>Type</th><th>Status</th><th>Version</th><th>Actions</th></tr>
				</thead>
				<tbody>
					{#each visibleForms as f (f.id)}
						<tr>
							<td>{f.title}</td>
							<td>{f.slug}</td>
							<td>
								{#if f.submissionMode === 'content_intake'}
									<span class="admin-badge admin-badge-accent">Content Intake</span>
									<a class="ml-2 underline" href="#/directory?tab=profiles">Directory</a>
								{:else}
									<span class="admin-badge admin-badge-primary">Form Submission</span>
								{/if}
							</td>
							<td>{f.formType}</td>
							<td>{f.status}</td>
							<td>v{f.version ?? 1}</td>
							<td>
								<button type="button" onclick={() => (editingFormId = f.id)}>Edit</button>
								<button type="button" onclick={() => (inspectingForm = { id: f.id, title: f.title })}>Used By</button>
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
		{/if}
	{/if}

	<ImpactGraphModal
		open={inspectingForm !== null}
		targetType="form"
		targetId={inspectingForm?.id ?? ''}
		targetLabel={inspectingForm?.title ?? ''}
		action="inspect"
		apiClient={api}
		onClose={() => (inspectingForm = null)}
	/>
</section>
