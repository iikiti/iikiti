<script lang="ts">
	import { onMount } from 'svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import PluginTrustBadges from './PluginTrustBadges.svelte';
	import { canConfirmPluginAction, computeEffectiveConflicts } from './pluginPreviewHelpers';

	interface Props {
		api: any;
		slug: string;
		version?: string | null;
		mode?: 'install' | 'update' | 'enable';
		onClose: () => void;
		onSuccess: (message: string) => void;
	}

	let { api, slug, version = null, mode = 'install', onClose, onSuccess }: Props = $props();

	let loading = $state(true);
	let submitting = $state(false);
	let error: string | null = $state(null);
	let rollbackInfo: any = $state(null);
	let preview: any = $state(null);
	let activeTab: 'security' | 'permissions' | 'privacy' | 'migrations' = $state('security');
	let activateAfterInstall = $state(true);
	let forceConflicts = $state(false);
	let sites: any[] = $state([]);
	let selectedSiteIds: string[] = $state([]);

	const effectiveConflicts = $derived.by(() =>
		computeEffectiveConflicts(preview, mode, activateAfterInstall, selectedSiteIds),
	);

	async function loadPreview() {
		loading = true;
		error = null;
		rollbackInfo = null;
		try {
			const [previewRes, sitesRes] = await Promise.all([
				api.request('/admin/plugins/preview', {
					method: 'POST',
					body: JSON.stringify({
						slug,
						version,
						mode,
						activate: activateAfterInstall,
						sites: selectedSiteIds,
					}),
				}),
				api.request('/sites').catch(() => []),
			]);
			preview = previewRes?.result ?? previewRes;
			const list = typeof api.extractItems === 'function'
				? api.extractItems(sitesRes)
				: (Array.isArray(sitesRes?.['hydra:member'])
					? sitesRes['hydra:member']
					: (Array.isArray(sitesRes?.member) ? sitesRes.member : (Array.isArray(sitesRes) ? sitesRes : [])));
			sites = list;
		} catch (e: any) {
			const body = e?.body ?? e?.data ?? e?.response ?? null;
			error = body?.message ?? body?.detail ?? e?.message ?? 'Failed to verify and preview plugin package.';
		} finally {
			loading = false;
		}
	}

	async function confirmAction() {
		if (!preview) return;
		submitting = true;
		error = null;
		rollbackInfo = null;
		try {
			const endpoint = mode === 'update'
				? '/admin/plugins/update'
				: mode === 'enable'
					? '/admin/plugins/enable'
					: '/admin/plugins/install';

			const payload: Record<string, any> = {
				slug,
				sites: selectedSiteIds,
				forceConflicts,
			};
			if (mode !== 'enable') {
				payload.version = preview.manifest?.version ?? version;
				payload.expectedChecksum = preview.expectedChecksum ?? null;
			}
			if (mode === 'install') {
				payload.activate = activateAfterInstall;
			}

			const res = await api.request(endpoint, {
				method: 'POST',
				body: JSON.stringify(payload),
			});
			onSuccess(res?.message ?? `Completed ${mode} for ${slug}.`);
		} catch (e: any) {
			const body = e?.body ?? e?.data ?? e?.response ?? null;
			const result = body?.result ?? null;
			if (result?.rolledBack) {
				rollbackInfo = result;
			}
			error = body?.message ?? body?.detail ?? e?.message ?? `Failed to ${mode} plugin.`;
		} finally {
			submitting = false;
		}
	}

	function toggleSite(id: string) {
		if (selectedSiteIds.includes(id)) {
			selectedSiteIds = selectedSiteIds.filter((s) => s !== id);
		} else {
			selectedSiteIds = [...selectedSiteIds, id];
		}
	}

	onMount(loadPreview);
</script>

<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true" aria-label="Plugin pre-install review">
	<div class="bg-surface border border-border rounded-xl shadow-xl w-full max-w-3xl max-h-[90vh] flex flex-col overflow-hidden">
		<div class="flex items-center justify-between px-6 py-4 border-b border-border">
			<div>
				<h2 class="text-lg font-semibold text-text">
					{mode === 'update' ? 'Review Update' : mode === 'enable' ? 'Review Activation' : 'Pre-Install Review'}: {preview?.manifest?.name ?? slug}
				</h2>
				{#if preview?.manifest}
					<p class="text-xs text-text-muted">
						<code>{preview.manifest.slug}</code> · v{preview.manifest.version}
					</p>
				{/if}
			</div>
			<button type="button" class="px-2 py-1 text-text-muted hover:text-text" onclick={onClose} aria-label="Close">✕</button>
		</div>

		<div class="p-6 overflow-y-auto flex-1 space-y-4">
			{#if rollbackInfo}
				<div class="p-4 rounded-lg border border-danger bg-danger-subtle text-danger space-y-2" data-testid="rollback-banner">
					<div class="font-semibold">Automatic Rollback Triggered (Container Rebuild Failed)</div>
					<p class="text-sm">{error}</p>
					<div class="text-xs space-y-1">
						<div>Recovery container rebuild: <strong>{rollbackInfo.recoveryRebuildSucceeded ? 'Succeeded' : 'Failed — check server logs'}</strong></div>
						{#if rollbackInfo.revertedMigrations?.length}
							<div>Reverted migrations: <code>{rollbackInfo.revertedMigrations.join(', ')}</code></div>
						{/if}
						{#if rollbackInfo.unrevertedMigrations?.length}
							<div>Unreverted upgrade migrations (preserved to avoid data loss): <code>{rollbackInfo.unrevertedMigrations.join(', ')}</code></div>
						{/if}
						{#if rollbackInfo.rebuildError}
							<pre class="mt-2 p-2 rounded bg-surface text-text text-xs overflow-x-auto max-h-32">{rollbackInfo.rebuildError}</pre>
						{/if}
					</div>
				</div>
			{:else if error}
				<div class="p-3 rounded-lg bg-danger-subtle text-danger text-sm">{error}</div>
			{/if}

			{#if loading}
				<LoadingState label="Downloading package, verifying Ed25519 signature & SHA-256 checksum, and generating dry-run DB migration preview…" />
			{:else if preview}
				<PluginTrustBadges
					kind={preview.manifest?.kind}
					state={preview.security?.state}
					source={preview.security?.source}
					verifiedSignature={preview.security?.signatureVerified}
				/>

				{#if preview.primaryCategoryConflict}
					<div class="p-3 rounded-lg border border-danger bg-danger-subtle text-danger text-sm space-y-1" data-testid="primary-category-conflict-banner">
						<div class="font-semibold">Primary Category Conflict (Blocked)</div>
						<p class="text-xs">
							Primary category <code>{preview.primaryCategoryConflict.category}</code> is already claimed by installed plugin
							<strong>{preview.primaryCategoryConflict.pluginName}</strong> (<code>{preview.primaryCategoryConflict.plugin}</code>).
							Only one plugin may be installed per primary category.
						</p>
					</div>
				{/if}

				{#if (preview.categoryWarnings ?? []).length > 0}
					<div class="p-3 rounded-lg border border-warning bg-warning-subtle text-warning text-sm space-y-1.5" data-testid="secondary-category-warnings-banner">
						<div class="font-semibold">Secondary Category Overlaps ({preview.categoryWarnings.length})</div>
						<ul class="list-disc pl-5 text-xs space-y-0.5">
							{#each preview.categoryWarnings as warning}
								<li>
									Category <code>{warning.category}</code> ({warning.candidateRole}) overlaps with
									<strong>{warning.pluginName}</strong> (<code>{warning.plugin}</code>, {warning.existingRole})
								</li>
							{/each}
						</ul>
					</div>
				{/if}

				<div class="flex gap-2 border-b border-border pb-2 text-sm">
					<button type="button" class="px-3 py-1.5 rounded-md {activeTab === 'security' ? 'bg-primary text-white' : 'text-text-muted hover:bg-surface-muted'}" onclick={() => (activeTab = 'security')}>
						Security & Trust
					</button>
					<button type="button" class="px-3 py-1.5 rounded-md {activeTab === 'permissions' ? 'bg-primary text-white' : 'text-text-muted hover:bg-surface-muted'}" onclick={() => (activeTab = 'permissions')}>
						Permissions ({Object.keys(preview.permissions ?? {}).length})
					</button>
					<button type="button" class="px-3 py-1.5 rounded-md {activeTab === 'privacy' ? 'bg-primary text-white' : 'text-text-muted hover:bg-surface-muted'}" onclick={() => (activeTab = 'privacy')}>
						Privacy, Outbound & Audit
					</button>
					<button type="button" class="px-3 py-1.5 rounded-md {activeTab === 'migrations' ? 'bg-primary text-white' : 'text-text-muted hover:bg-surface-muted'}" onclick={() => (activeTab = 'migrations')}>
						DB Migrations ({preview.migrations?.pendingVersions?.length ?? 0})
					</button>
				</div>

				{#if activeTab === 'security'}
					<div class="space-y-3 text-sm">
						<div class="grid grid-cols-2 gap-3 p-3 rounded-lg bg-surface-muted">
							<div><span class="text-text-muted">Source:</span> <strong>{preview.security?.source}</strong></div>
							<div><span class="text-text-muted">Review State:</span> <strong>{preview.security?.state}</strong></div>
							<div><span class="text-text-muted">Ed25519 Signature:</span> <strong>{preview.security?.signatureVerified ? 'Verified' : 'Not signed'}</strong></div>
							<div><span class="text-text-muted">Signed By:</span> <strong>{preview.security?.signedBy ?? '—'}</strong></div>
							<div class="col-span-2"><span class="text-text-muted">SHA-256:</span> <code class="text-xs break-all">{preview.security?.checksum ?? '—'}</code></div>
							<div><span class="text-text-muted">Scope:</span> <strong>{preview.manifest?.scope}</strong></div>
							<div><span class="text-text-muted">Compatibility:</span> <code>{preview.security?.iikitiVersion ?? preview.manifest?.iikitiVersion ?? '—'}</code></div>
							<div><span class="text-text-muted">Primary Category:</span> <code>{preview.manifest?.primaryCategory || '—'}</code></div>
							<div>
								<span class="text-text-muted">Secondary Categories:</span>
								{#if (preview.manifest?.secondaryCategories ?? []).length > 0}
									<span>{preview.manifest.secondaryCategories.join(', ')}</span>
								{:else}
									<span>—</span>
								{/if}
							</div>
						</div>
						{#if Object.keys(preview.manifest?.composerRequire ?? {}).length > 0}
							<div>
								<h4 class="font-medium mb-1">Composer Packages</h4>
								<ul class="list-disc pl-5 text-xs">
									{#each Object.entries(preview.manifest.composerRequire) as [pkg, ver]}
										<li><code>{pkg}: {ver}</code></li>
									{/each}
								</ul>
							</div>
						{/if}
						{#if Object.keys(preview.manifest?.npmRequire ?? {}).length > 0}
							<div>
								<h4 class="font-medium mb-1">npm / JS Packages</h4>
								<ul class="list-disc pl-5 text-xs">
									{#each Object.entries(preview.manifest.npmRequire) as [pkg, ver]}
										<li><code>{pkg}: {ver}</code></li>
									{/each}
								</ul>
							</div>
						{/if}
					</div>
				{:else if activeTab === 'permissions'}
					<div class="space-y-3 text-sm">
						{#if Object.keys(preview.permissions ?? {}).length === 0}
							<p class="text-text-muted">No custom permissions declared.</p>
						{:else}
							<ul class="space-y-2">
								{#each Object.entries(preview.permissions) as [permKey, permMeta]}
									<li class="p-2.5 rounded border border-border">
										<div class="font-medium"><code>{permKey}</code></div>
										{#if (permMeta as any)?.description}
											<div class="text-xs text-text-muted">{(permMeta as any).description}</div>
										{/if}
									</li>
								{/each}
							</ul>
						{/if}

						{#if effectiveConflicts.length > 0}
							<div class="p-3 rounded-lg border border-warning bg-warning-subtle space-y-2">
								<div class="font-semibold text-warning">Action Conflicts Detected ({effectiveConflicts.length})</div>
								<ul class="list-disc pl-5 text-xs">
									{#each effectiveConflicts as conflict}
										<li>Site #{conflict.site}: conflicts with <code>{conflict.plugin}</code> on action <code>{conflict.action}</code></li>
									{/each}
								</ul>
								<label class="flex items-center gap-2 text-xs font-medium">
									<input type="checkbox" bind:checked={forceConflicts} />
									Override declared action conflicts (recorded in audit log)
								</label>
							</div>
						{/if}
					</div>
				{:else if activeTab === 'privacy'}
					<div class="space-y-4 text-sm">
						<div>
							<h4 class="font-semibold mb-1">Privacy & Cookies</h4>
							<p class="text-xs text-text-muted mb-2">
								Handles personal data: <strong>{preview.privacy?.handles_personal_data ? 'Yes' : 'No'}</strong>
							</p>
							{#if (preview.privacy?.cookies ?? []).length > 0}
								<table class="w-full text-xs border border-border rounded">
									<thead class="bg-surface-muted">
										<tr>
											<th class="text-left p-2">Cookie</th>
											<th class="text-left p-2">Category</th>
											<th class="text-left p-2">Duration</th>
											<th class="text-left p-2">Purpose</th>
										</tr>
									</thead>
									<tbody>
										{#each preview.privacy.cookies as cookie}
											<tr class="border-t border-border">
												<td class="p-2"><code>{cookie.name}</code></td>
												<td class="p-2">{cookie.category}</td>
												<td class="p-2">{cookie.duration}</td>
												<td class="p-2">{cookie.purpose}</td>
											</tr>
										{/each}
									</tbody>
								</table>
							{:else}
								<p class="text-xs text-text-muted">No cookies declared in <code>plugin.json</code>.</p>
							{/if}
							{#if (preview.privacy?.external_domains ?? []).length > 0}
								<div class="mt-2 text-xs">
									<span class="font-medium">External Domains:</span> {preview.privacy.external_domains.join(', ')}
								</div>
							{/if}
						</div>

						<div>
							<h4 class="font-semibold mb-1">Declared Outbound Channels ({(preview.outboundChannels ?? []).length})</h4>
							{#if (preview.outboundChannels ?? []).length === 0}
								<p class="text-xs text-text-muted">No outbound channels declared in <code>plugin.json</code>.</p>
							{:else}
								<ul class="space-y-1 text-xs">
									{#each preview.outboundChannels as channel}
										<li class="p-2 rounded border border-border">
											<strong>{channel.name}</strong> ({channel.type}){channel.destination ? ` → ${channel.destination}` : ''}
											{#if channel.description}<div class="text-text-muted">{channel.description}</div>{/if}
										</li>
									{/each}
								</ul>
							{/if}
						</div>

						<div>
							<h4 class="font-semibold mb-1">Declared Audit Actions ({(preview.auditActions ?? []).length})</h4>
							{#if (preview.auditActions ?? []).length === 0}
								<p class="text-xs text-text-muted">No custom audit actions declared in <code>plugin.json</code>.</p>
							{:else}
								<div class="flex flex-wrap gap-1.5">
									{#each preview.auditActions as action}
										<code class="px-2 py-0.5 rounded bg-surface-muted text-xs">{action}</code>
									{/each}
								</div>
							{/if}
						</div>
					</div>
				{:else if activeTab === 'migrations'}
					<div class="space-y-3 text-sm">
						{#if !preview.migrations?.autoRunEnabled}
							<div class="p-3 rounded bg-warning-subtle text-warning text-xs">
								<code>PLUGIN_MIGRATIONS_AUTO_RUN</code> is disabled. Pending migrations must be executed via CLI before activation.
							</div>
						{/if}
						{#if (preview.migrations?.pendingVersions ?? []).length === 0}
							<p class="text-text-muted">No pending database migrations.</p>
						{:else}
							<p class="text-xs text-text-muted">
								Dry-run SQL preview ({preview.migrations.pendingVersions.length} pending version(s), {preview.migrations.totalStatements} SQL statement(s)):
							</p>
							{#each preview.migrations.pendingVersions as ver}
								<details open class="border border-border rounded-lg p-3">
									<summary class="cursor-pointer font-mono text-xs font-semibold">{ver}</summary>
									<pre class="mt-2 p-2 rounded bg-surface-muted text-xs overflow-x-auto">{(preview.migrations.statementsByVersion?.[ver] ?? []).join(';\n')};</pre>
								</details>
							{/each}
						{/if}
					</div>
				{/if}

				{#if mode === 'install'}
					<div class="pt-3 border-t border-border space-y-2 text-sm">
						<label class="flex items-center gap-2">
							<input type="checkbox" bind:checked={activateAfterInstall} />
							<span>Activate immediately after installation</span>
						</label>
						{#if activateAfterInstall && sites.length > 0}
							<div class="text-xs text-text-muted">Target sites (leave unchecked for all sites):</div>
							<div class="flex flex-wrap gap-2">
								{#each sites as site (site.id)}
									<label class="flex items-center gap-1.5 text-xs px-2 py-1 rounded border border-border">
										<input
											type="checkbox"
											checked={selectedSiteIds.includes(String(site.id))}
											onchange={() => toggleSite(String(site.id))}
										/>
										{site.name ?? site.domain ?? `Site #${site.id}`}
									</label>
								{/each}
							</div>
						{/if}
					</div>
				{/if}
			{/if}
		</div>

		<div class="flex items-center justify-end gap-2 px-6 py-4 border-t border-border bg-surface-muted/40">
			<button type="button" class="px-4 py-2 rounded-lg border border-border text-sm" onclick={onClose} disabled={submitting}>
				Cancel
			</button>
			<button
				type="button"
				class="px-4 py-2 rounded-lg bg-primary text-white text-sm font-medium disabled:opacity-50"
				onclick={confirmAction}
				disabled={!canConfirmPluginAction(preview, effectiveConflicts, forceConflicts, loading, submitting)}
			>
				{#if submitting}
					Working…
				{:else if mode === 'update'}
					Confirm & Update
				{:else if mode === 'enable'}
					Confirm & Enable
				{:else}
					Confirm & Install
				{/if}
			</button>
		</div>
	</div>
</div>
