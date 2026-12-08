<script lang="ts">
	import { onMount, onDestroy } from 'svelte';
	import * as Y from 'yjs';
	import type { ApiClient } from '$lib/api';
	import {
		createFormUndoManager,
		removeFormField,
		seedFormDoc,
		setFormMeta,
		upsertFormField,
		yjsToFormPayload,
		type FormDocPayload,
	} from './yjsForm';
	import { RoomCollabClient } from './formCollab';
	import FormRevisionsPanel from './FormRevisionsPanel.svelte';

	interface Props {
		api: ApiClient;
		formId: number;
		onClose: () => void;
	}

	let { api, formId, onClose }: Props = $props();

	let form = $state<FormDocPayload | null>(null);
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
	let statusMessage = $state('');
	let errorMessage = $state('');
	let saving = $state(false);

	let ydoc: Y.Doc | null = null;
	let undoManager: Y.UndoManager | null = null;
	let collabClient: RoomCollabClient | null = null;

	const isReadOnly = $derived(editingMode?.effectiveMode === 'exclusive' && lockState.status !== 'acquired');

	function cleanup(): void {
		collabClient?.disconnect();
		collabClient = null;
		undoManager?.destroy();
		undoManager = null;
		ydoc?.destroy();
		ydoc = null;
	}

	async function loadForm(): Promise<void> {
		cleanup();
		staleEpochNotice = null;
		errorMessage = '';
		try {
			const data = await api.get<any>(`/api/admin/plugins/iikiti-forms/forms/${formId}`);
			const f = data.form;
			version = f.version ?? 1;
			epoch = f.contentEpoch ?? 0;
			etag = f.etag ?? '';
			editingMode = data.editingMode ?? null;

			ydoc = new Y.Doc();
			seedFormDoc(ydoc, f);
			form = yjsToFormPayload(ydoc);
			undoManager = createFormUndoManager(ydoc);
			ydoc.on('update', (_u, origin) => {
				if ((origin === 'remote' || origin === undoManager) && ydoc) {
					form = yjsToFormPayload(ydoc);
				}
			});

			collabClient = new RoomCollabClient(
				`/api/admin/plugins/iikiti-forms/forms/${formId}/room`,
				ydoc,
				api,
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
			errorMessage = e?.message ?? 'Failed to load form.';
		}
	}

	function addField(): void {
		if (!ydoc || isReadOnly) return;
		const id = `f_${Date.now()}`;
		upsertFormField(ydoc, { id, name: id, label: 'New Field', type: 'text', required: false });
		form = yjsToFormPayload(ydoc);
	}

	async function saveForm(saveMode: 'manual' | 'autosave' = 'manual'): Promise<void> {
		if (!form || isReadOnly) return;
		saving = true;
		errorMessage = '';
		statusMessage = '';
		try {
			const headers: Record<string, string> = { 'If-Match': etag || String(version) };
			if (lockState.lockToken && collabClient) {
				headers['X-Editor-Lock-Token'] = lockState.lockToken;
				headers['X-Editor-Tab-Id'] = collabClient.getTabId();
			}
			const res = await api.request<any>(`/api/admin/plugins/iikiti-forms/forms/${formId}`, {
				method: 'PUT',
				headers,
				body: JSON.stringify({ ...form, epoch, saveMode }),
			});
			version = res.form?.version ?? version;
			epoch = res.form?.contentEpoch ?? epoch;
			etag = res.form?.etag ?? etag;
			statusMessage = `Saved form (v${version}).`;
		} catch (e: any) {
			errorMessage = e?.message ?? 'Failed to save form (possible version conflict or lock error).';
		} finally {
			saving = false;
		}
	}

	onMount(() => {
		void loadForm();
	});

	onDestroy(() => {
		cleanup();
	});
</script>

<section class="iikiti-form-editor" aria-label="Form Editor">
	<header>
		<button type="button" onclick={onClose}>Back to Forms</button>
		<span>Status: {collabStatus} | Peers: {peers.length} | v{version}</span>
		<button type="button" disabled={isReadOnly} onclick={() => undoManager?.undo()}>Undo</button>
		<button type="button" disabled={isReadOnly} onclick={() => undoManager?.redo()}>Redo</button>
		<button type="button" onclick={() => (showRevisions = !showRevisions)}>{showRevisions ? 'Hide History' : 'History'}</button>
		<button type="button" disabled={saving || isReadOnly} onclick={() => saveForm('manual')}>{saving ? 'Saving...' : 'Save Form'}</button>
	</header>

	{#if staleEpochNotice}
		<div role="alert">
			Form was restored or replaced in another session.
			<button type="button" onclick={loadForm}>Reload latest form</button>
		</div>
	{/if}

	{#if isReadOnly}
		<div role="alert">
			Read-only: locked by {lockState.holder?.displayName ?? 'another editor'}.
			{#if lockState.canTakeover}
				<button type="button" onclick={() => collabClient?.takeover()}>Take over lock</button>
			{/if}
		</div>
	{/if}

	{#if statusMessage}<p role="status">{statusMessage}</p>{/if}
	{#if errorMessage}<p role="alert">{errorMessage}</p>{/if}

	{#if form}
		<label>
			Title
			<input type="text" disabled={isReadOnly} value={form.title} oninput={(e) => { const v = (e.target as HTMLInputElement).value; if (ydoc) { setFormMeta(ydoc, 'title', v); form = yjsToFormPayload(ydoc); } }} />
		</label>
		<label>
			Status
			<select disabled={isReadOnly} value={form.status} onchange={(e) => { const v = (e.target as HTMLSelectElement).value; if (ydoc) { setFormMeta(ydoc, 'status', v); form = yjsToFormPayload(ydoc); } }}>
				<option value="active">Active</option>
				<option value="paused">Paused</option>
				<option value="archived">Archived</option>
			</select>
		</label>

		<h3>Fields</h3>
		<button type="button" disabled={isReadOnly} onclick={addField}>Add Field</button>
		<ul>
			{#each form.fieldsSchema as f (f.id)}
				<li>
					<input type="text" disabled={isReadOnly} value={f.label ?? ''} oninput={(e) => { if (ydoc) { upsertFormField(ydoc, { ...f, label: (e.target as HTMLInputElement).value }); form = yjsToFormPayload(ydoc); } }} />
					<button type="button" disabled={isReadOnly} onclick={() => { if (ydoc) { removeFormField(ydoc, f.id); form = yjsToFormPayload(ydoc); } }}>Remove</button>
				</li>
			{/each}
		</ul>

		{#if showRevisions && collabClient}
			<FormRevisionsPanel
				{api}
				{formId}
				{etag}
				{version}
				lockToken={lockState.lockToken}
				tabId={collabClient.getTabId()}
				{isReadOnly}
				onRestored={loadForm}
			/>
		{/if}
	{/if}
</section>
