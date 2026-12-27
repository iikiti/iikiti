<script lang="ts">
	import { onMount, onDestroy } from 'svelte';
	import * as Y from 'yjs';
	import type { ApiClient } from '$lib/api';
	import { BrokenReferencesBanner } from '@iikiti/ui';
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
	let pendingModeChange = $state<'standard' | 'content_intake' | null>(null);
	let modeDialogEl = $state<HTMLDialogElement | null>(null);
	let modeSelectEl = $state<HTMLSelectElement | null>(null);

	function openModeDialog(next: 'standard' | 'content_intake'): void {
		pendingModeChange = next;
		modeDialogEl?.showModal();
	}

	function closeModeDialog(): void {
		modeDialogEl?.close();
		pendingModeChange = null;
		modeSelectEl?.focus();
	}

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

	let newFieldType = $state('text');

	const FIELD_TYPES = [
		{ value: 'text', label: 'Text' },
		{ value: 'email', label: 'Email' },
		{ value: 'textarea', label: 'Text Area' },
		{ value: 'number', label: 'Number' },
		{ value: 'select', label: 'Select' },
		{ value: 'checkbox', label: 'Checkbox' },
		{ value: 'phone', label: 'Phone' },
		{ value: 'address', label: 'Address' },
		{ value: 'consent', label: 'Consent' },
		{ value: 'signature', label: 'Signature' },
		{ value: 'payment', label: 'Payment' },
	];

	function addField(): void {
		if (!ydoc || isReadOnly) return;
		const rand = typeof crypto !== 'undefined' && crypto.randomUUID ? crypto.randomUUID().slice(0, 8) : `${Date.now()}_${Math.random().toString(36).slice(2, 6)}`;
		const id = `f_${rand}`;
		const base: Record<string, unknown> = {
			id,
			name: id,
			label: newFieldType === 'signature' ? 'Signature' : newFieldType === 'payment' ? 'Payment' : 'New Field',
			type: newFieldType,
			required: false,
		};
		if (newFieldType === 'payment') {
			base.paymentMode = 'fixed';
			base.gatewayCode = 'stripe';
			base.currency = 'USD';
			base.amountMinor = 1000;
		}
		upsertFormField(ydoc, base as any);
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
	<BrokenReferencesBanner sourceType="form" sourceId={formId} apiClient={api} />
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

	<p role="status" aria-live="polite" aria-atomic="true" hidden={!statusMessage}>{statusMessage}</p>
	<p role="alert" aria-live="assertive" aria-atomic="true" hidden={!errorMessage}>{errorMessage}</p>

	{#if form}
		{#if form.submissionMode === 'content_intake'}
			<div role="note" class="admin-card border-l-4 px-4 py-3 text-sm">
				<strong>Content Intake Mode:</strong> Submissions create draft Custom Content entries and enter Editorial Review — they are not standard inbox-only messages.
				<a class="underline ml-2" href="#/directory?tab=profiles">Open Directory Manager</a>
			</div>
		{/if}

		<dialog
			bind:this={modeDialogEl}
			aria-labelledby="mode-dialog-title"
			aria-describedby="mode-dialog-desc"
			class="admin-card p-6 max-w-md space-y-4"
			oncancel={(e) => { e.preventDefault(); closeModeDialog(); }}
		>
			<h2 id="mode-dialog-title" class="text-base font-semibold">Confirm Submission Mode Change</h2>
			<p id="mode-dialog-desc" class="text-sm">
				{#if pendingModeChange === 'content_intake'}
					Switch to <strong>Content Intake</strong> mode? Submissions will create draft Custom Content entries and route through Editorial Review instead of the regular Forms Inbox.
				{:else}
					Switch back to <strong>Standard Form</strong> mode? Submissions will go to the regular Forms Inbox and object mappings will no longer execute.
				{/if}
			</p>
			<div class="flex gap-2 justify-end">
				<button type="button" class="admin-btn admin-btn-secondary" onclick={closeModeDialog}>Cancel</button>
				<button type="button" class="admin-btn admin-btn-primary" onclick={() => {
					if (ydoc && pendingModeChange) {
						setFormMeta(ydoc, 'submissionMode', pendingModeChange);
						form = yjsToFormPayload(ydoc);
					}
					closeModeDialog();
				}}>Confirm Change</button>
			</div>
		</dialog>

		<label>
			Title
			<input type="text" disabled={isReadOnly} value={form.title} oninput={(e) => { const v = (e.target as HTMLInputElement).value; if (ydoc) { setFormMeta(ydoc, 'title', v); form = yjsToFormPayload(ydoc); } }} />
		</label>
		<label>
			Submission Mode
			<select bind:this={modeSelectEl} disabled={isReadOnly} value={form.submissionMode ?? 'standard'} onchange={(e) => {
				const next = (e.target as HTMLSelectElement).value as 'standard' | 'content_intake';
				if (next !== (form?.submissionMode ?? 'standard')) {
					(e.target as HTMLSelectElement).value = form?.submissionMode ?? 'standard';
					openModeDialog(next);
				}
			}}>
				<option value="standard">Standard Form Submission (Inbox Only)</option>
				<option value="content_intake">Content Intake (Creates Draft CMS Entries)</option>
			</select>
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
		<select disabled={isReadOnly} bind:value={newFieldType} aria-label="New field type">
			{#each FIELD_TYPES as ft (ft.value)}
				<option value={ft.value}>{ft.label}</option>
			{/each}
		</select>
		<button type="button" disabled={isReadOnly} onclick={addField}>Add Field</button>
		<ul>
			{#each form.fieldsSchema as f (f.id)}
				<li>
					<input type="text" aria-label="Field label" disabled={isReadOnly} value={f.label ?? ''} oninput={(e) => { if (ydoc) { upsertFormField(ydoc, { ...f, label: (e.target as HTMLInputElement).value }); form = yjsToFormPayload(ydoc); } }} />
					<select disabled={isReadOnly} value={f.type ?? 'text'} aria-label="Field type" onchange={(e) => {
						if (!ydoc) return;
						const nextType = (e.target as HTMLSelectElement).value;
						const next: Record<string, unknown> = { ...f, type: nextType };
						if (nextType === 'payment') {
							next.paymentMode = f.paymentMode ?? 'fixed';
							next.gatewayCode = f.gatewayCode ?? 'stripe';
							next.currency = f.currency ?? 'USD';
							next.amountMinor = f.amountMinor ?? 1000;
						}
						upsertFormField(ydoc, next as any);
						form = yjsToFormPayload(ydoc);
					}}>
						{#each FIELD_TYPES as ft (ft.value)}
							<option value={ft.value}>{ft.label}</option>
						{/each}
					</select>
					<label>
						<input type="checkbox" disabled={isReadOnly} checked={Boolean(f.required)} onchange={(e) => { if (ydoc) { upsertFormField(ydoc, { ...f, required: (e.target as HTMLInputElement).checked }); form = yjsToFormPayload(ydoc); } }} />
						Required
					</label>
					{#if f.type === 'payment'}
						<select disabled={isReadOnly} value={f.paymentMode ?? 'fixed'} aria-label="Payment mode" onchange={(e) => { if (ydoc) { upsertFormField(ydoc, { ...f, paymentMode: (e.target as HTMLSelectElement).value }); form = yjsToFormPayload(ydoc); } }}>
							<option value="fixed">Fixed</option>
							<option value="preset_options">Preset Options</option>
							<option value="user_amount">Custom Amount</option>
						</select>
						<input type="text" disabled={isReadOnly} value={f.gatewayCode ?? 'stripe'} placeholder="Gateway (e.g. stripe)" aria-label="Payment gateway" oninput={(e) => { if (ydoc) { upsertFormField(ydoc, { ...f, gatewayCode: (e.target as HTMLInputElement).value }); form = yjsToFormPayload(ydoc); } }} />
						<input type="text" maxlength="3" disabled={isReadOnly} value={f.currency ?? 'USD'} placeholder="USD" aria-label="Payment currency" oninput={(e) => { if (ydoc) { upsertFormField(ydoc, { ...f, currency: (e.target as HTMLInputElement).value.toUpperCase() }); form = yjsToFormPayload(ydoc); } }} />
						{#if (f.paymentMode ?? 'fixed') === 'fixed'}
							<input type="number" min="1" disabled={isReadOnly} value={f.amountMinor ?? 1000} aria-label="Fixed amount (minor units)" oninput={(e) => { if (ydoc) { upsertFormField(ydoc, { ...f, amountMinor: Number((e.target as HTMLInputElement).value) || 0 }); form = yjsToFormPayload(ydoc); } }} />
						{:else if f.paymentMode === 'user_amount'}
							<input type="number" min="1" disabled={isReadOnly} value={f.minAmountMinor ?? 100} aria-label="Minimum amount (minor units)" oninput={(e) => { if (ydoc) { upsertFormField(ydoc, { ...f, minAmountMinor: Number((e.target as HTMLInputElement).value) || 100 }); form = yjsToFormPayload(ydoc); } }} />
							<input type="number" min="1" disabled={isReadOnly} value={f.maxAmountMinor ?? 1000000} aria-label="Maximum amount (minor units)" oninput={(e) => { if (ydoc) { upsertFormField(ydoc, { ...f, maxAmountMinor: Number((e.target as HTMLInputElement).value) || 1000000 }); form = yjsToFormPayload(ydoc); } }} />
						{/if}
					{/if}
					<button type="button" disabled={isReadOnly} onclick={() => { if (ydoc) { removeFormField(ydoc, f.id); form = yjsToFormPayload(ydoc); } }}>Remove</button>
				</li>
			{/each}
		</ul>

		<h3>Save &amp; Resume</h3>
		<label>
			<input type="checkbox" disabled={isReadOnly} checked={Boolean(form.saveResumeConfig?.enabled)} onchange={(e) => { if (ydoc) { ydoc.getMap('configs').set('saveResumeConfig', { ...(form?.saveResumeConfig ?? {}), enabled: (e.target as HTMLInputElement).checked }); form = yjsToFormPayload(ydoc); } }} />
			Enable save-and-resume drafts
		</label>
		<label>
			Draft TTL (days)
			<input type="number" min="1" max="90" disabled={isReadOnly} value={Number(form.saveResumeConfig?.ttlDays ?? 14)} oninput={(e) => { if (ydoc) { ydoc.getMap('configs').set('saveResumeConfig', { ...(form?.saveResumeConfig ?? {}), ttlDays: Number((e.target as HTMLInputElement).value) || 14 }); form = yjsToFormPayload(ydoc); } }} />
		</label>

		<h3>PDF Receipts &amp; Contracts</h3>
		<label>
			<input type="checkbox" disabled={isReadOnly} checked={Boolean(form.pdfConfig?.attachToNotifications)} onchange={(e) => { if (ydoc) { ydoc.getMap('configs').set('pdfConfig', { ...(form?.pdfConfig ?? {}), attachToNotifications: (e.target as HTMLInputElement).checked }); form = yjsToFormPayload(ydoc); } }} />
			Attach generated PDF to notification emails
		</label>
		<label>
			Default Template
			<select disabled={isReadOnly} value={String(form.pdfConfig?.defaultTemplate ?? 'receipt')} onchange={(e) => { if (ydoc) { ydoc.getMap('configs').set('pdfConfig', { ...(form?.pdfConfig ?? {}), defaultTemplate: (e.target as HTMLSelectElement).value }); form = yjsToFormPayload(ydoc); } }}>
				<option value="receipt">Receipt</option>
				<option value="contract">Contract / Agreement</option>
			</select>
		</label>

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
