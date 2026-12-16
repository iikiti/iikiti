<script lang="ts">
	import type { WorkflowTransition, WorkflowTransitionMetadata } from './workflowGraphAdapter';

	let {
		transition,
		allPlaceIds,
		finalPlaces,
		editable = true,
		actions = [],
		policyKeys = [],
		isAssetProcessor = false,
		onRename,
		onUpdate,
		onDelete,
	}: {
		transition: WorkflowTransition;
		allPlaceIds: string[];
		finalPlaces: string[];
		editable?: boolean;
		actions?: string[];
		policyKeys?: string[];
		isAssetProcessor?: boolean;
		onRename: (newName: string) => string | null;
		onUpdate: (next: WorkflowTransition) => void;
		onDelete: () => void;
	} = $props();

	let draftName = $state('');
	let renameError = $state('');

	$effect(() => {
		draftName = transition.name;
		renameError = '';
	});

	function commitRename() {
		if (!editable || draftName.trim() === transition.name) return;
		const err = onRename(draftName.trim());
		renameError = err ?? '';
		if (err) draftName = transition.name;
	}

	function patchMeta(patch: Partial<WorkflowTransitionMetadata>) {
		if (!editable) return;
		const next: WorkflowTransitionMetadata = { ...(transition.metadata ?? {}), ...patch };
		for (const key of Object.keys(next) as Array<keyof WorkflowTransitionMetadata>) {
			const val = next[key];
			if (val === undefined || val === '' || val === false || (Array.isArray(val) && val.length === 0)) {
				delete next[key];
			}
		}
		onUpdate({ ...transition, metadata: next });
	}

	function togglePlace(field: 'from' | 'to', placeId: string, checked: boolean) {
		if (!editable) return;
		const current = transition[field];
		const next = checked ? Array.from(new Set([...current, placeId])) : current.filter((id) => id !== placeId);
		if (next.length === 0) return;
		onUpdate({ ...transition, [field]: next });
	}

	function toggleGuard(guardKey: string, checked: boolean) {
		if (!editable) return;
		const current = transition.metadata?.guardKeys ?? [];
		const next = checked ? Array.from(new Set([...current, guardKey])) : current.filter((k) => k !== guardKey);
		patchMeta({ guardKeys: next });
	}

	let finalSet = $derived(new Set(finalPlaces));
</script>

<div class="space-y-3 text-xs">
	<div class="flex items-center justify-between">
		<div class="font-semibold uppercase tracking-wider text-text-muted">Transition Inspector</div>
		{#if editable}
			<button type="button" class="text-[11px] text-rose-400 hover:underline" onclick={onDelete}>Delete transition</button>
		{/if}
	</div>

	<label class="block">
		<span class="text-text-muted">Transition Name</span>
		<input
			type="text"
			class="mt-1 w-full font-mono px-2 py-1 rounded border border-border bg-surface"
			bind:value={draftName}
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
			value={transition.metadata?.label ?? ''}
			disabled={!editable}
			oninput={(e) => {
				const v = (e.target as HTMLInputElement).value;
				patchMeta({ label: v.trim() ? v : undefined });
			}}
		/>
	</label>

	<div class="grid grid-cols-2 gap-2">
		<div class="rounded border border-border p-2">
			<div class="font-medium text-text-muted mb-1">From ({transition.from.length})</div>
			<div class="space-y-1 max-h-28 overflow-y-auto">
				{#each allPlaceIds as pid}
					{@const checked = transition.from.includes(pid)}
					<label class="flex items-center gap-1.5">
						<input
							type="checkbox"
							{checked}
							disabled={!editable || (!checked && finalSet.has(pid)) || (checked && transition.from.length <= 1)}
							onchange={(e) => togglePlace('from', pid, (e.target as HTMLInputElement).checked)}
						/>
						<span class="truncate font-mono text-[11px]">{pid}</span>
					</label>
				{/each}
			</div>
		</div>
		<div class="rounded border border-border p-2">
			<div class="font-medium text-text-muted mb-1">To ({transition.to.length})</div>
			<div class="space-y-1 max-h-28 overflow-y-auto">
				{#each allPlaceIds as pid}
					{@const checked = transition.to.includes(pid)}
					<label class="flex items-center gap-1.5">
						<input
							type="checkbox"
							{checked}
							disabled={!editable || (checked && transition.to.length <= 1)}
							onchange={(e) => togglePlace('to', pid, (e.target as HTMLInputElement).checked)}
						/>
						<span class="truncate font-mono text-[11px]">{pid}</span>
					</label>
				{/each}
			</div>
		</div>
	</div>

	<label class="block">
		<span class="text-text-muted">Action Key</span>
		<select
			class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface"
			value={transition.metadata?.actionKey ?? ''}
			disabled={!editable}
			onchange={(e) => patchMeta({ actionKey: (e.target as HTMLSelectElement).value || undefined })}
		>
			<option value="">None</option>
			{#if transition.metadata?.actionKey && !actions.includes(transition.metadata.actionKey)}
				<option value={transition.metadata.actionKey}>{transition.metadata.actionKey} (unregistered)</option>
			{/if}
			{#each actions as action}
				<option value={action}>{action}</option>
			{/each}
		</select>
	</label>

	<details class="rounded border border-border p-2" open={(transition.metadata?.guardKeys?.length ?? 0) > 0}>
		<summary class="cursor-pointer font-medium">Guard Keys ({transition.metadata?.guardKeys?.length ?? 0})</summary>
		<div class="mt-2 space-y-1 max-h-32 overflow-y-auto">
			{#if policyKeys.length === 0}
				<div class="text-text-muted">No policies registered.</div>
			{:else}
				{#each Array.from(new Set([...policyKeys, ...(transition.metadata?.guardKeys ?? [])])) as pk}
					<label class="flex items-center gap-1.5">
						<input
							type="checkbox"
							checked={(transition.metadata?.guardKeys ?? []).includes(pk)}
							disabled={!editable}
							onchange={(e) => toggleGuard(pk, (e.target as HTMLInputElement).checked)}
						/>
						<span class="font-mono text-[11px] truncate">{pk}{policyKeys.includes(pk) ? '' : ' (unregistered)'}</span>
					</label>
				{/each}
			{/if}
		</div>
	</details>

	<div class="flex flex-wrap items-center gap-3">
		<label class="flex items-center gap-1.5">
			<input
				type="checkbox"
				checked={Boolean(transition.metadata?.automatic)}
				disabled={!editable}
				onchange={(e) => patchMeta({ automatic: (e.target as HTMLInputElement).checked })}
			/>
			<span>Automatic</span>
		</label>
		<label class="flex items-center gap-1.5">
			<span class="text-text-muted">Navigation</span>
			<select
				class="px-1.5 py-0.5 rounded border border-border bg-surface"
				value={transition.metadata?.navigation ?? ''}
				disabled={!editable}
				onchange={(e) => {
					const v = (e.target as HTMLSelectElement).value;
					patchMeta({ navigation: v === 'forward' || v === 'back' ? v : undefined });
				}}
			>
				<option value="">Default</option>
				<option value="forward">forward</option>
				<option value="back">back</option>
			</select>
		</label>
	</div>

	{#if isAssetProcessor}
		<details class="rounded border border-border p-2" open>
			<summary class="cursor-pointer font-medium">Asset Processor Flags</summary>
			<div class="mt-2 space-y-2">
				<label class="block">
					<span class="text-text-muted">Asset operation</span>
					<select
						class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface"
						value={transition.metadata?.assetOperation ?? ''}
						disabled={!editable}
						onchange={(e) => {
							const v = (e.target as HTMLSelectElement).value;
							patchMeta({ assetOperation: v === 'start' || v === 'complete' || v === 'fail' || v === 'skip' ? v : undefined });
						}}
					>
						<option value="">None</option>
						<option value="start">start</option>
						<option value="complete">complete</option>
						<option value="fail">fail</option>
						<option value="skip">skip</option>
					</select>
				</label>
				<div class="flex flex-wrap gap-2">
					<label class="flex items-center gap-1">
						<input type="checkbox" checked={Boolean(transition.metadata?.incrementAttempts)} disabled={!editable} onchange={(e) => patchMeta({ incrementAttempts: (e.target as HTMLInputElement).checked })} />
						<span>incrementAttempts</span>
					</label>
					<label class="flex items-center gap-1">
						<input type="checkbox" checked={Boolean(transition.metadata?.clearLastError)} disabled={!editable} onchange={(e) => patchMeta({ clearLastError: (e.target as HTMLInputElement).checked })} />
						<span>clearLastError</span>
					</label>
					<label class="flex items-center gap-1">
						<input type="checkbox" checked={Boolean(transition.metadata?.setLastError)} disabled={!editable} onchange={(e) => patchMeta({ setLastError: (e.target as HTMLInputElement).checked })} />
						<span>setLastError</span>
					</label>
				</div>
			</div>
		</details>
	{/if}
</div>
