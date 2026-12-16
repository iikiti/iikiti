<script lang="ts">
	import type {
		WorkflowEditorPlace,
		WorkflowFormField,
		WorkflowHumanTask,
		WorkflowPlaceMetadata,
		WorkflowVisibility,
	} from './workflowGraphAdapter';

	let {
		place,
		isInitial,
		isFinal,
		hasOutgoingTransitions,
		editable = true,
		executionMode = 'durable',
		assignmentResolvers = [],
		mfaFactors = [],
		formFieldTypes = ['text', 'textarea', 'email', 'number', 'choice', 'checkbox'],
		onRename,
		onToggleInitial,
		onToggleFinal,
		onUpdateMetadata,
		onDelete,
	}: {
		place: WorkflowEditorPlace;
		isInitial: boolean;
		isFinal: boolean;
		hasOutgoingTransitions: boolean;
		editable?: boolean;
		executionMode?: 'durable' | 'session';
		assignmentResolvers?: string[];
		mfaFactors?: string[];
		formFieldTypes?: string[];
		onRename: (newId: string) => string | null;
		onToggleInitial: (checked: boolean) => void;
		onToggleFinal: (checked: boolean) => void;
		onUpdateMetadata: (next: WorkflowPlaceMetadata) => void;
		onDelete: () => void;
	} = $props();

	let draftId = $state('');
	let renameError = $state('');

	$effect(() => {
		draftId = place.id;
		renameError = '';
	});

	function commitRename() {
		if (!editable || draftId.trim() === place.id) return;
		const err = onRename(draftId.trim());
		renameError = err ?? '';
		if (err) draftId = place.id;
	}

	function patchMeta(patch: Partial<WorkflowPlaceMetadata>) {
		if (!editable) return;
		const next: WorkflowPlaceMetadata = { ...place.metadata, ...patch };
		for (const key of Object.keys(next) as Array<keyof WorkflowPlaceMetadata>) {
			if (next[key] === undefined) delete next[key];
		}
		onUpdateMetadata(next);
	}

	// Human Task helpers
	let humanTaskTargetType = $derived.by((): 'assignmentKey' | 'roleKey' | 'userId' => {
		const ht = place.metadata.humanTask;
		if (!ht) return 'roleKey';
		if (ht.assignmentKey !== undefined) return 'assignmentKey';
		if (ht.userId !== undefined) return 'userId';
		return 'roleKey';
	});

	function toggleHumanTask(enabled: boolean) {
		if (!editable) return;
		if (!enabled) {
			patchMeta({ humanTask: undefined });
			return;
		}
		const defaultTask: WorkflowHumanTask =
			assignmentResolvers.length > 0
				? { assignmentKey: assignmentResolvers[0], label: place.metadata.label || place.id }
				: { roleKey: 'ROLE_SITE_MANAGER', label: place.metadata.label || place.id };
		patchMeta({ humanTask: defaultTask });
	}

	function setHumanTaskTargetType(type: 'assignmentKey' | 'roleKey' | 'userId') {
		if (!editable || !place.metadata.humanTask) return;
		const next: WorkflowHumanTask = {};
		if (place.metadata.humanTask.label) next.label = place.metadata.humanTask.label;
		if (type === 'assignmentKey') next.assignmentKey = assignmentResolvers[0] ?? '';
		else if (type === 'roleKey') next.roleKey = 'ROLE_SITE_MANAGER';
		else next.userId = '';
		patchMeta({ humanTask: next });
	}

	function updateHumanTaskField(field: keyof WorkflowHumanTask, value: string) {
		if (!editable || !place.metadata.humanTask) return;
		const next: WorkflowHumanTask = { ...place.metadata.humanTask };
		if (field === 'label') {
			if (value.trim()) next.label = value;
			else delete next.label;
		} else {
			(next as Record<string, unknown>)[field] = value;
		}
		patchMeta({ humanTask: next });
	}

	// Form helpers
	function toggleForm(enabled: boolean) {
		if (!editable) return;
		if (!enabled) {
			patchMeta({ form: undefined });
			return;
		}
		patchMeta({ form: { fields: [] } });
	}

	function addFormField() {
		if (!editable) return;
		const form = place.metadata.form ?? { fields: [] };
		const existing = new Set(form.fields.map((f) => f.name));
		let idx = form.fields.length + 1;
		while (existing.has(`field_${idx}`)) idx++;
		const nextField: WorkflowFormField = {
			name: `field_${idx}`,
			type: formFieldTypes[0] ?? 'text',
			label: `Field ${idx}`,
			required: false,
		};
		patchMeta({ form: { ...form, fields: [...form.fields, nextField] } });
	}

	function updateFormField(index: number, patch: Partial<WorkflowFormField>) {
		if (!editable || !place.metadata.form) return;
		const fields = place.metadata.form.fields.map((f, i) => {
			if (i !== index) return f;
			const next = { ...f, ...patch };
			if (patch.type !== undefined && patch.type !== 'choice' && next.options && 'choices' in next.options) {
				const rest = { ...next.options };
				delete rest.choices;
				next.options = Object.keys(rest).length > 0 ? rest : undefined;
			}
			if (next.options === undefined) delete next.options;
			return next;
		});
		patchMeta({ form: { ...place.metadata.form, fields } });
	}

	function removeFormField(index: number) {
		if (!editable || !place.metadata.form) return;
		const fields = place.metadata.form.fields.filter((_, i) => i !== index);
		patchMeta({ form: { ...place.metadata.form, fields } });
	}

	function updateFieldChoices(index: number, raw: string) {
		if (!editable || !place.metadata.form) return;
		const field = place.metadata.form.fields[index];
		const choices: Record<string, string> = Object.create(null);
		for (const line of raw.split('\n')) {
			const trimmed = line.trim();
			if (!trimmed) continue;
			const [k, ...rest] = trimmed.split(':');
			const key = k.trim();
			if (!key) continue;
			choices[key] = rest.length > 0 ? rest.join(':').trim() || key : key;
		}
		const nextOptions: Record<string, unknown> = { ...(field.options ?? {}) };
		if (Object.keys(choices).length > 0) {
			nextOptions.choices = choices;
		} else {
			delete nextOptions.choices;
		}
		updateFormField(index, { options: Object.keys(nextOptions).length > 0 ? nextOptions : undefined });
	}

	function formatFieldChoices(field: WorkflowFormField): string {
		const choices = field.options?.choices;
		if (!choices || typeof choices !== 'object') return '';
		return Object.entries(choices as Record<string, unknown>)
			.map(([k, v]) => `${k}: ${String(v)}`)
			.join('\n');
	}

	// Visibility helpers
	function updateVisibility(patch: Partial<WorkflowVisibility>) {
		if (!editable) return;
		const next: WorkflowVisibility = { ...(place.metadata.visibility ?? {}), ...patch };
		for (const key of Object.keys(next) as Array<keyof WorkflowVisibility>) {
			const val = next[key];
			if (val === undefined || val === false || (Array.isArray(val) && val.length === 0)) {
				delete next[key];
			}
		}
		patchMeta({ visibility: Object.keys(next).length > 0 ? next : undefined });
	}

	function toggleVisibilityPermission(perm: string, checked: boolean) {
		const current = place.metadata.visibility?.permissions ?? [];
		const next = checked ? Array.from(new Set([...current, perm])) : current.filter((p) => p !== perm);
		updateVisibility({ permissions: next });
	}
</script>

<div class="space-y-3 text-xs">
	<div class="flex items-center justify-between">
		<div class="font-semibold uppercase tracking-wider text-text-muted">Place Inspector</div>
		{#if editable}
			<button type="button" class="text-[11px] text-rose-400 hover:underline" onclick={onDelete}>Delete place</button>
		{/if}
	</div>

	<label class="block">
		<span class="text-text-muted">Place ID</span>
		<input
			type="text"
			class="mt-1 w-full font-mono px-2 py-1 rounded border border-border bg-surface"
			bind:value={draftId}
			disabled={!editable}
			onblur={commitRename}
			onkeydown={(e) => { if (e.key === 'Enter') commitRename(); }}
		/>
	</label>
	{#if renameError}
		<div class="text-rose-400">{renameError}</div>
	{/if}

	<label class="block">
		<span class="text-text-muted">Label</span>
		<input
			type="text"
			class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface"
			value={place.metadata.label ?? ''}
			disabled={!editable}
			oninput={(e) => {
				const v = (e.target as HTMLInputElement).value;
				patchMeta({ label: v.trim() ? v : undefined });
			}}
		/>
	</label>

	<div class="flex flex-wrap gap-3 pt-1">
		<label class="flex items-center gap-1.5">
			<input type="checkbox" checked={isInitial} disabled={!editable} onchange={(e) => onToggleInitial((e.target as HTMLInputElement).checked)} />
			<span>Initial place</span>
		</label>
		<label class="flex items-center gap-1.5" title={hasOutgoingTransitions ? 'Remove outgoing transitions before marking as final' : ''}>
			<input
				type="checkbox"
				checked={isFinal}
				disabled={!editable || (!isFinal && hasOutgoingTransitions)}
				onchange={(e) => onToggleFinal((e.target as HTMLInputElement).checked)}
			/>
			<span>Final place</span>
		</label>
	</div>
	{#if !isFinal && hasOutgoingTransitions}
		<p class="text-[11px] text-text-muted">Remove outgoing transitions to mark this place as final.</p>
	{/if}

	<!-- Human Task -->
	<details class="rounded border border-border p-2" open={Boolean(place.metadata.humanTask)}>
		<summary class="cursor-pointer font-medium">Human Task</summary>
		<div class="mt-2 space-y-2">
			<label class="flex items-center gap-1.5">
				<input type="checkbox" checked={Boolean(place.metadata.humanTask)} disabled={!editable} onchange={(e) => toggleHumanTask((e.target as HTMLInputElement).checked)} />
				<span>Require human task</span>
			</label>
			{#if place.metadata.humanTask}
				<label class="block">
					<span class="text-text-muted">Assignment target</span>
					<select
						class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface"
						value={humanTaskTargetType}
						disabled={!editable}
						onchange={(e) => setHumanTaskTargetType((e.target as HTMLSelectElement).value as 'assignmentKey' | 'roleKey' | 'userId')}
					>
						<option value="roleKey">Site Role (roleKey)</option>
						<option value="assignmentKey">Assignment Resolver (assignmentKey)</option>
						<option value="userId">Direct User (userId)</option>
					</select>
				</label>
				{#if humanTaskTargetType === 'assignmentKey'}
					<label class="block">
						<span class="text-text-muted">Resolver key</span>
						<select
							class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface"
							value={place.metadata.humanTask.assignmentKey ?? ''}
							disabled={!editable}
							onchange={(e) => updateHumanTaskField('assignmentKey', (e.target as HTMLSelectElement).value)}
						>
							<option value="">Select resolver…</option>
							{#if place.metadata.humanTask.assignmentKey && !assignmentResolvers.includes(place.metadata.humanTask.assignmentKey)}
								<option value={place.metadata.humanTask.assignmentKey}>{place.metadata.humanTask.assignmentKey} (unregistered)</option>
							{/if}
							{#each assignmentResolvers as key}
								<option value={key}>{key}</option>
							{/each}
						</select>
					</label>
				{:else if humanTaskTargetType === 'roleKey'}
					<label class="block">
						<span class="text-text-muted">Role key</span>
						<input
							type="text"
							class="mt-1 w-full font-mono px-2 py-1 rounded border border-border bg-surface"
							value={place.metadata.humanTask.roleKey ?? ''}
							placeholder="ROLE_SITE_MANAGER"
							disabled={!editable}
							oninput={(e) => updateHumanTaskField('roleKey', (e.target as HTMLInputElement).value)}
						/>
					</label>
				{:else}
					<label class="block">
						<span class="text-text-muted">User ID</span>
						<input
							type="text"
							class="mt-1 w-full font-mono px-2 py-1 rounded border border-border bg-surface"
							value={String(place.metadata.humanTask.userId ?? '')}
							disabled={!editable}
							oninput={(e) => updateHumanTaskField('userId', (e.target as HTMLInputElement).value)}
						/>
					</label>
				{/if}
				<label class="block">
					<span class="text-text-muted">Task label</span>
					<input
						type="text"
						class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface"
						value={place.metadata.humanTask.label ?? ''}
						disabled={!editable}
						oninput={(e) => updateHumanTaskField('label', (e.target as HTMLInputElement).value)}
					/>
				</label>
			{/if}
		</div>
	</details>

	<!-- Form -->
	<details class="rounded border border-border p-2" open={Boolean(place.metadata.form)}>
		<summary class="cursor-pointer font-medium">Form Fields</summary>
		<div class="mt-2 space-y-2">
			<label class="flex items-center gap-1.5">
				<input type="checkbox" checked={Boolean(place.metadata.form)} disabled={!editable} onchange={(e) => toggleForm((e.target as HTMLInputElement).checked)} />
				<span>Attach form step</span>
			</label>
			{#if place.metadata.form}
				{#if executionMode === 'durable' && !place.metadata.humanTask}
					<div class="text-amber-400">Durable form places also require a Human Task assignment.</div>
				{/if}
				<div class="space-y-2">
					{#each place.metadata.form.fields as field, idx (idx)}
						<div class="rounded border border-border/70 p-2 space-y-1.5 bg-surface-muted/30">
							<div class="flex items-center justify-between gap-1">
								<input
									type="text"
									class="w-full font-mono px-1.5 py-0.5 rounded border border-border bg-surface"
									value={field.name}
									placeholder="field_name"
									disabled={!editable}
									oninput={(e) => updateFormField(idx, { name: (e.target as HTMLInputElement).value })}
								/>
								{#if editable}
									<button type="button" class="text-rose-400 px-1" onclick={() => removeFormField(idx)}>×</button>
								{/if}
							</div>
							<div class="grid grid-cols-2 gap-1.5">
								<select
									class="px-1.5 py-0.5 rounded border border-border bg-surface"
									value={field.type ?? 'text'}
									disabled={!editable}
									onchange={(e) => updateFormField(idx, { type: (e.target as HTMLSelectElement).value })}
								>
									{#each formFieldTypes as ft}
										<option value={ft}>{ft}</option>
									{/each}
								</select>
								<input
									type="text"
									class="px-1.5 py-0.5 rounded border border-border bg-surface"
									value={field.label ?? ''}
									placeholder="Label"
									disabled={!editable}
									oninput={(e) => {
										const v = (e.target as HTMLInputElement).value;
										updateFormField(idx, { label: v.trim() ? v : undefined });
									}}
								/>
							</div>
							<label class="flex items-center gap-1.5">
								<input
									type="checkbox"
									checked={Boolean(field.required)}
									disabled={!editable}
									onchange={(e) => updateFormField(idx, { required: (e.target as HTMLInputElement).checked })}
								/>
								<span>Required</span>
							</label>
							{#if field.type === 'choice'}
								<label class="block">
									<span class="text-[10px] text-text-muted">Choices (one <code>key: Label</code> per line)</span>
									<textarea
										rows="2"
										class="mt-0.5 w-full font-mono text-[10px] px-1.5 py-1 rounded border border-border bg-surface"
										value={formatFieldChoices(field)}
										disabled={!editable}
										onchange={(e) => updateFieldChoices(idx, (e.target as HTMLTextAreaElement).value)}
									></textarea>
								</label>
							{/if}
						</div>
					{/each}
				</div>
				{#if editable}
					<button type="button" class="px-2 py-1 rounded border border-border hover:bg-surface-hover" onclick={addFormField}>+ Add field</button>
				{/if}
			{/if}
		</div>
	</details>

	<!-- MFA Factor -->
	{#if executionMode === 'session' || place.metadata.mfaFactorKey}
		<details class="rounded border border-border p-2" open={Boolean(place.metadata.mfaFactorKey)}>
			<summary class="cursor-pointer font-medium">MFA Factor</summary>
			<div class="mt-2">
				<select
					class="w-full px-2 py-1 rounded border border-border bg-surface"
					value={place.metadata.mfaFactorKey ?? ''}
					disabled={!editable}
					onchange={(e) => {
						const v = (e.target as HTMLSelectElement).value;
						patchMeta({ mfaFactorKey: v || undefined });
					}}
				>
					<option value="">None</option>
					{#if place.metadata.mfaFactorKey && !mfaFactors.includes(place.metadata.mfaFactorKey)}
						<option value={place.metadata.mfaFactorKey}>{place.metadata.mfaFactorKey} (unregistered)</option>
					{/if}
					{#each mfaFactors as factor}
						<option value={factor}>{factor}</option>
					{/each}
				</select>
			</div>
		</details>
	{/if}

	<!-- Publishing & Visibility -->
	<details class="rounded border border-border p-2" open={Boolean(place.metadata.publishingRole || place.metadata.liveState || place.metadata.visibility)}>
		<summary class="cursor-pointer font-medium">Publishing &amp; Visibility</summary>
		<div class="mt-2 space-y-2">
			<label class="block">
				<span class="text-text-muted">Publishing role</span>
				<select
					class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface"
					value={place.metadata.publishingRole ?? ''}
					disabled={!editable}
					onchange={(e) => {
						const v = (e.target as HTMLSelectElement).value;
						patchMeta({ publishingRole: v || undefined });
					}}
				>
					<option value="">None</option>
					<option value="draft">draft</option>
					<option value="review">review</option>
					<option value="approved">approved</option>
					<option value="scheduled">scheduled</option>
					<option value="published">published</option>
					<option value="archived">archived</option>
				</select>
			</label>
			<label class="flex items-center gap-1.5">
				<input
					type="checkbox"
					checked={Boolean(place.metadata.liveState)}
					disabled={!editable}
					onchange={(e) => {
						const live = (e.target as HTMLInputElement).checked;
						let nextVis = place.metadata.visibility;
						if (!live && nextVis?.public) {
							const cleaned: WorkflowVisibility = { ...nextVis };
							delete cleaned.public;
							nextVis = Object.keys(cleaned).length > 0 ? cleaned : undefined;
						}
						patchMeta({ liveState: live ? true : undefined, visibility: nextVis });
					}}
				/>
				<span>Live state (publicly deliverable)</span>
			</label>
			<div class="space-y-1 pt-1 border-t border-border/60">
				<div class="text-[11px] font-medium text-text-muted">Visibility</div>
				{#if place.metadata.liveState}
					<label class="flex items-center gap-1.5">
						<input
							type="checkbox"
							checked={Boolean(place.metadata.visibility?.public)}
							disabled={!editable}
							onchange={(e) => updateVisibility({ public: (e.target as HTMLInputElement).checked })}
						/>
						<span>Public</span>
					</label>
				{/if}
				<label class="flex items-center gap-1.5">
					<input
						type="checkbox"
						checked={Boolean(place.metadata.visibility?.allowCreator)}
						disabled={!editable}
						onchange={(e) => updateVisibility({ allowCreator: (e.target as HTMLInputElement).checked })}
					/>
					<span>Allow creator</span>
				</label>
				<label class="flex items-center gap-1.5">
					<input
						type="checkbox"
						checked={Boolean(place.metadata.visibility?.allowTaskAssignee)}
						disabled={!editable}
						onchange={(e) => updateVisibility({ allowTaskAssignee: (e.target as HTMLInputElement).checked })}
					/>
					<span>Allow task assignee</span>
				</label>
				<label class="block">
					<span class="text-text-muted">Roles (comma-separated)</span>
					<input
						type="text"
						class="mt-0.5 w-full font-mono px-2 py-1 rounded border border-border bg-surface"
						value={(place.metadata.visibility?.roles ?? []).join(', ')}
						placeholder="ROLE_EDITOR, ROLE_SITE_MANAGER"
						disabled={!editable}
						onchange={(e) => {
							const roles = (e.target as HTMLInputElement).value
								.split(',')
								.map((s) => s.trim())
								.filter(Boolean);
							updateVisibility({ roles });
						}}
					/>
				</label>
				<div class="flex flex-wrap gap-2 pt-0.5">
					{#each ['read', 'write', 'publish'] as perm}
						<label class="flex items-center gap-1">
							<input
								type="checkbox"
								checked={(place.metadata.visibility?.permissions ?? []).includes(perm)}
								disabled={!editable}
								onchange={(e) => toggleVisibilityPermission(perm, (e.target as HTMLInputElement).checked)}
							/>
							<span>{perm}</span>
						</label>
					{/each}
				</div>
			</div>
		</div>
	</details>
</div>
