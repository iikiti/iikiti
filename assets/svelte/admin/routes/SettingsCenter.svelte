<script lang="ts">
	import { onMount, onDestroy } from 'svelte';
	import * as Y from 'yjs';
	import {
		createSettingsUndoManager,
		seedSettingsDoc,
		setSettingsField,
		yjsToSettingsValues,
		type SettingsSchemaField,
	} from '../settings/yjsSettings';
	import { RoomCollabClient } from '../settings/settingsCollab';

	interface Props {
		api: any;
		scope?: 'application' | 'site' | 'user';
		targetId?: number;
		initialNamespace?: string;
	}

	let { api, scope = 'site', targetId = 1, initialNamespace = '' }: Props = $props();

	let activeScope = $state<'application' | 'site' | 'user'>(scope);
	let activeTargetId = $state<number>(targetId);
	let schemas = $state<any[]>([]);
	let selectedNamespace = $state<string>(initialNamespace);
	let currentSchema = $state<any>(null);
	let values = $state<Record<string, any>>({});
	let secretInputs = $state<Record<string, string>>({});
	let version = $state(1);
	let epoch = $state(0);
	let etag = $state('');
	let editingMode = $state<any>(null);
	let collabStatus = $state<'disconnected' | 'polling' | 'connecting' | 'connected'>('disconnected');
	let peers = $state<any[]>([]);
	let lockState = $state<{ status: string; holder: any; canTakeover: boolean; lockToken: string | null }>({
		status: 'none',
		holder: null,
		canTakeover: false,
		lockToken: null,
	});
	let staleEpochNotice = $state<any>(null);
	let showRevisions = $state(false);
	let revisions = $state<any[]>([]);
	let checkpointNote = $state('');
	let diffResult = $state<any>(null);
	let statusMessage = $state('');
	let errorMessage = $state('');
	let saving = $state(false);

	let ydoc: Y.Doc | null = null;
	let undoManager: Y.UndoManager | null = null;
	let collabClient: RoomCollabClient | null = null;

	const isReadOnly = $derived(editingMode?.effectiveMode === 'exclusive' && lockState.status !== 'acquired');

	async function loadSchemas(): Promise<void> {
		errorMessage = '';
		try {
			const data = await api.request(`/admin/settings/schemas?scope=${activeScope}`);
			schemas = Array.isArray(data?.schemas) ? data.schemas : [];
			if (!selectedNamespace && schemas.length > 0) {
				selectedNamespace = schemas[0].namespace;
			}
			if (selectedNamespace) {
				await loadNamespace(selectedNamespace);
			}
		} catch (e: any) {
			errorMessage = e?.message ?? 'Failed to load settings schemas.';
		}
	}

	function cleanupCollab(): void {
		collabClient?.disconnect();
		collabClient = null;
		undoManager?.destroy();
		undoManager = null;
		ydoc?.destroy();
		ydoc = null;
	}

	async function loadNamespace(ns: string): Promise<void> {
		cleanupCollab();
		selectedNamespace = ns;
		staleEpochNotice = null;
		errorMessage = '';
		statusMessage = '';
		secretInputs = {};

		try {
			const data = await api.request(`/admin/settings/${activeScope}/${activeTargetId}/${ns}`);
			currentSchema = data.schema;
			values = data.values ?? {};
			version = data.version ?? 1;
			epoch = data.contentEpoch ?? 0;
			etag = data.etag ?? '';
			editingMode = data.editingMode ?? null;

			ydoc = new Y.Doc();
			const schemaFields = (currentSchema?.fields ?? []) as SettingsSchemaField[];
			const sensitiveKeys = new Set(schemaFields.filter((f) => f.sensitive || f.type === 'secret').map((f) => f.key));
			seedSettingsDoc(ydoc, values, schemaFields);
			undoManager = createSettingsUndoManager(ydoc);
			ydoc.on('update', (_u, origin) => {
				if (origin === 'remote' || origin === undoManager) {
					values = { ...values, ...yjsToSettingsValues(ydoc!, sensitiveKeys) };
				}
			});

			collabClient = new RoomCollabClient(
				`/admin/settings/${activeScope}/${activeTargetId}/${ns}/room`,
				ydoc,
				{ post: (url, body) => api.request(url, { method: 'POST', body: JSON.stringify(body) }) },
				epoch,
				{
					onStatus: (s) => (collabStatus = s),
					onPeers: (p) => (peers = p),
					onLockState: (l) => (lockState = l),
					onStaleEpoch: (n) => (staleEpochNotice = n),
				},
			);
			await collabClient.connect();
		} catch (e: any) {
			errorMessage = e?.message ?? 'Failed to load settings.';
		}
	}

	function onFieldChange(field: SettingsSchemaField, nextVal: unknown): void {
		if (isReadOnly) return;
		values = { ...values, [field.key]: nextVal };
		if (ydoc) {
			const sensitiveKeys = new Set(
				((currentSchema?.fields ?? []) as SettingsSchemaField[]).filter((f) => f.sensitive || f.type === 'secret').map((f) => f.key),
			);
			setSettingsField(ydoc, field.key, nextVal, sensitiveKeys);
		}
	}

	async function saveSettings(): Promise<void> {
		if (!selectedNamespace || isReadOnly) return;
		saving = true;
		errorMessage = '';
		statusMessage = '';
		try {
			const schemaFields = (currentSchema?.fields ?? []) as SettingsSchemaField[];
			const sensitiveKeys = new Set(schemaFields.filter((f) => f.sensitive || f.type === 'secret').map((f) => f.key));
			const payloadValues: Record<string, any> = {};
			for (const [k, v] of Object.entries(values)) {
				if (!sensitiveKeys.has(k)) {
					payloadValues[k] = v;
				}
			}
			for (const [k, v] of Object.entries(secretInputs)) {
				if (v.trim() !== '') {
					payloadValues[k] = v.trim();
				}
			}
			const headers: Record<string, string> = { 'If-Match': etag || String(version) };
			if (lockState.lockToken && collabClient) {
				headers['X-Editor-Lock-Token'] = lockState.lockToken;
				headers['X-Editor-Tab-Id'] = collabClient.getTabId();
			}
			const res = await api.request(`/admin/settings/${activeScope}/${activeTargetId}/${selectedNamespace}`, {
				method: 'PUT',
				headers,
				body: JSON.stringify({ values: payloadValues, epoch, saveMode: 'manual' }),
			});
			values = res.values ?? values;
			version = res.version ?? version;
			epoch = res.contentEpoch ?? epoch;
			etag = res.etag ?? etag;
			secretInputs = {};
			statusMessage = `Saved (v${version}).`;
			if (showRevisions) {
				await loadRevisions();
			}
		} catch (e: any) {
			errorMessage = e?.message ?? 'Failed to save settings (possible conflict or lock error).';
		} finally {
			saving = false;
		}
	}

	async function loadRevisions(): Promise<void> {
		if (!selectedNamespace) return;
		const data = await api.request(`/admin/settings/${activeScope}/${activeTargetId}/${selectedNamespace}/revisions`);
		revisions = Array.isArray(data?.revisions) ? data.revisions : [];
	}

	async function createCheckpoint(): Promise<void> {
		if (!selectedNamespace) return;
		await api.request(`/admin/settings/${activeScope}/${activeTargetId}/${selectedNamespace}/revisions/checkpoints`, {
			method: 'POST',
			body: JSON.stringify({ note: checkpointNote || 'Manual checkpoint' }),
		});
		checkpointNote = '';
		await loadRevisions();
	}

	async function viewDiff(revNumber: number): Promise<void> {
		if (!selectedNamespace) return;
		diffResult = await api.request(`/admin/settings/${activeScope}/${activeTargetId}/${selectedNamespace}/revisions/diff?from=${revNumber}&to=current`);
	}

	async function restoreRevision(revNumber: number): Promise<void> {
		if (!selectedNamespace) return;
		const headers: Record<string, string> = { 'If-Match': etag || String(version) };
		if (lockState.lockToken && collabClient) {
			headers['X-Editor-Lock-Token'] = lockState.lockToken;
			headers['X-Editor-Tab-Id'] = collabClient.getTabId();
		}
		await api.request(`/admin/settings/${activeScope}/${activeTargetId}/${selectedNamespace}/revisions/${revNumber}/restore`, {
			method: 'POST',
			headers,
			body: JSON.stringify({ note: `Restored from revision #${revNumber}` }),
		});
		await loadNamespace(selectedNamespace);
		await loadRevisions();
		statusMessage = `Restored to revision #${revNumber}.`;
	}

	onMount(() => {
		void loadSchemas();
	});

	onDestroy(() => {
		cleanupCollab();
	});
</script>

<section class="iikiti-settings-center" aria-label="Unified Settings Center">
	<header>
		<h1>Settings &amp; Preferences</h1>
		<div class="scope-tabs">
			<button type="button" aria-pressed={activeScope === 'site'} onclick={() => { activeScope = 'site'; selectedNamespace = ''; void loadSchemas(); }}>Site</button>
			<button type="button" aria-pressed={activeScope === 'application'} onclick={() => { activeScope = 'application'; selectedNamespace = ''; void loadSchemas(); }}>Application</button>
			<button type="button" aria-pressed={activeScope === 'user'} onclick={() => { activeScope = 'user'; selectedNamespace = ''; void loadSchemas(); }}>My Preferences</button>
		</div>
	</header>

	<div class="settings-layout">
		<aside>
			<ul>
				{#each schemas as s (s.namespace)}
					<li>
						<button type="button" aria-current={selectedNamespace === s.namespace ? 'page' : undefined} onclick={() => loadNamespace(s.namespace)}>
							{s.label}
						</button>
					</li>
				{/each}
			</ul>
		</aside>

		<main>
			{#if staleEpochNotice}
				<div role="alert" class="banner-warning">
					Settings were restored or replaced in another session.
					<button type="button" onclick={() => loadNamespace(selectedNamespace)}>Reload latest</button>
				</div>
			{/if}

			{#if isReadOnly}
				<div role="alert" class="banner-lock">
					Read-only: currently locked by {lockState.holder?.displayName ?? 'another editor'}.
					{#if lockState.canTakeover}
						<button type="button" onclick={() => collabClient?.takeover()}>Take over lock</button>
					{/if}
				</div>
			{/if}

			{#if statusMessage}<p role="status">{statusMessage}</p>{/if}
			{#if errorMessage}<p role="alert">{errorMessage}</p>{/if}

			{#if currentSchema}
				<div class="toolbar">
					<span>Status: {collabStatus} | Peers: {peers.length} | v{version}</span>
					<button type="button" disabled={isReadOnly} onclick={() => undoManager?.undo()}>Undo</button>
					<button type="button" disabled={isReadOnly} onclick={() => undoManager?.redo()}>Redo</button>
					<button type="button" onclick={() => { showRevisions = !showRevisions; if (showRevisions) void loadRevisions(); }}>
						{showRevisions ? 'Hide History' : 'History'}
					</button>
					<button type="button" disabled={saving || isReadOnly} onclick={saveSettings}>
						{saving ? 'Saving...' : 'Save Settings'}
					</button>
				</div>

				<h2>{currentSchema.label}</h2>
				{#if currentSchema.description}<p>{currentSchema.description}</p>{/if}

				{#each currentSchema.fields as field (field.key)}
					<div class="field-row">
						<label>
							<span>{field.label}</span>
							{#if field.sensitive || field.type === 'secret'}
								<input
									type="password"
									disabled={isReadOnly}
									placeholder={values[field.key]?.configured ? '******** (configured — enter to rotate)' : 'Not configured'}
									bind:value={secretInputs[field.key]}
								/>
							{:else if field.type === 'bool'}
								<input type="checkbox" disabled={isReadOnly} checked={Boolean(values[field.key])} onchange={(e) => onFieldChange(field, (e.target as HTMLInputElement).checked)} />
							{:else if field.type === 'int' || field.type === 'float'}
								<input type="number" disabled={isReadOnly} value={values[field.key] ?? ''} oninput={(e) => onFieldChange(field, Number((e.target as HTMLInputElement).value))} />
							{:else if field.type === 'select' && Array.isArray(field.options)}
								<select disabled={isReadOnly} value={values[field.key] ?? ''} onchange={(e) => onFieldChange(field, (e.target as HTMLSelectElement).value)}>
									{#each field.options as opt}
										<option value={opt.value}>{opt.label}</option>
									{/each}
								</select>
							{:else if field.type === 'text'}
								<textarea disabled={isReadOnly} value={values[field.key] ?? ''} oninput={(e) => onFieldChange(field, (e.target as HTMLTextAreaElement).value)}></textarea>
							{:else}
								<input type="text" disabled={isReadOnly} value={Array.isArray(values[field.key]) ? values[field.key].join(', ') : (values[field.key] ?? '')} oninput={(e) => onFieldChange(field, field.type === 'list' ? (e.target as HTMLInputElement).value.split(',').map((s) => s.trim()).filter(Boolean) : (e.target as HTMLInputElement).value)} />
							{/if}
						</label>
					</div>
				{/each}

				{#if showRevisions}
					<section class="revisions-panel" aria-label="Settings Revision History">
						<h3>Revision History</h3>
						<div>
							<input type="text" placeholder="Checkpoint note..." bind:value={checkpointNote} />
							<button type="button" onclick={createCheckpoint}>Save Checkpoint</button>
						</div>
						<ul>
							{#each revisions as rev (rev.revisionNumber)}
								<li>
									<strong>#{rev.revisionNumber}</strong> [{rev.kind}] by {rev.authorLabel ?? 'System'} ({rev.createdAt})
									{#if rev.changeNote} — <em>{rev.changeNote}</em>{/if}
									<button type="button" onclick={() => viewDiff(rev.revisionNumber)}>Diff</button>
									<button type="button" disabled={isReadOnly} onclick={() => restoreRevision(rev.revisionNumber)}>Restore</button>
								</li>
							{/each}
						</ul>
						{#if diffResult}
							<pre>{JSON.stringify(diffResult.diff, null, 2)}</pre>
						{/if}
					</section>
				{/if}
			{/if}
		</main>
	</div>
</section>
