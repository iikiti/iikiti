<script lang="ts">
	import { onMount } from 'svelte';
	import ModalDialog from '$components/ModalDialog.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import PluginTrustBadges from './PluginTrustBadges.svelte';
	import {
		canConfirmPluginAction,
		computeEffectiveConflicts,
		getConfirmDisabledReason,
		isExternalPreview,
		requiresExternalWarningAck,
	} from './pluginPreviewHelpers';

	interface Props {
		api: any;
		slug: string;
		version?: string | null;
		mode?: 'install' | 'update' | 'enable';
		initialPreview?: any;
		externalInstall?: {
			provider: 'git' | 'archive_upload';
			source: Record<string, any>;
			credentials: Record<string, any> | null;
		} | null;
		onClose: () => void;
		onSuccess: (message: string) => void;
	}

	let {
		api,
		slug,
		version = null,
		mode = 'install',
		initialPreview = null,
		externalInstall = null,
		onClose,
		onSuccess,
	}: Props = $props();

	let loading = $state(true);
	let submitting = $state(false);
	let error: string | null = $state(null);
	let rollbackInfo: any = $state(null);
	let preview: any = $state(null);
	let activeTab: 'security' | 'permissions' | 'privacy' | 'migrations' = $state('security');
	let activateAfterInstall = $state(true);
	let forceConflicts = $state(false);
	let acknowledgeSecurityWarning = $state(false);
	let sites: any[] = $state([]);
	let selectedSiteIds: string[] = $state([]);

	const isExternal = $derived(isExternalPreview(preview));
	const needsExternalAck = $derived(requiresExternalWarningAck(preview, mode));
	const effectiveConflicts = $derived.by(() =>
		computeEffectiveConflicts(preview, mode, activateAfterInstall, selectedSiteIds),
	);
	const disabledReason = $derived(
		getConfirmDisabledReason(preview, effectiveConflicts, forceConflicts, acknowledgeSecurityWarning, mode),
	);
	const modalTitle = $derived(
		`${mode === 'update' ? 'Review Update' : mode === 'enable' ? 'Review Activation' : 'Pre-Install Review'}: ${preview?.manifest?.name ?? slug}`,
	);

	async function loadPreview() {
		loading = true;
		error = null;
		rollbackInfo = null;
		try {
			if (initialPreview) {
				preview = initialPreview;
				const sitesRes = await api.request('/sites').catch(() => []);
				sites = extractSites(sitesRes);
				return;
			}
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
			sites = extractSites(sitesRes);
		} catch (e: any) {
			const body = e?.body ?? e?.data ?? e?.response ?? null;
			error = body?.message ?? body?.detail ?? e?.message ?? 'Failed to verify and preview plugin package.';
		} finally {
			loading = false;
		}
	}

	function extractSites(sitesRes: any): any[] {
		if (typeof api.extractItems === 'function') {
			return api.extractItems(sitesRes);
		}
		if (Array.isArray(sitesRes?.['hydra:member'])) return sitesRes['hydra:member'];
		if (Array.isArray(sitesRes?.member)) return sitesRes.member;
		return Array.isArray(sitesRes) ? sitesRes : [];
	}

	async function confirmAction() {
		if (!preview) return;
		submitting = true;
		error = null;
		rollbackInfo = null;
		try {
			if (externalInstall) {
				const res = await api.request('/admin/plugins/external/install', {
					method: 'POST',
					body: JSON.stringify({
						provider: externalInstall.provider,
						mode: mode === 'update' ? 'update' : 'install',
						sites: selectedSiteIds,
						activate: activateAfterInstall,
						forceConflicts,
						expectedChecksum: preview.expectedChecksum ?? null,
						acknowledgeSecurityWarning,
						source: externalInstall.source,
						credentials: externalInstall.credentials,
					}),
				});
				onSuccess(res?.message ?? `Completed external ${mode} for ${slug}.`);
				return;
			}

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
			if (needsExternalAck) {
				payload.acknowledgeSecurityWarning = acknowledgeSecurityWarning;
			}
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

<ModalDialog title={modalTitle} width={760} closeable={!submitting} onClose={onClose}>
	<div class="p-5 space-y-4 text-sm">
		{#if preview?.manifest}
			<p class="text-xs text-text-muted">
				<code>{preview.manifest.slug}</code> · v{preview.manifest.version}
			</p>
		{/if}

		{#if rollbackInfo}
			<div class="p-4 rounded-lg border border-danger bg-danger-subtle text-text space-y-2" role="alert" data-testid="rollback-banner">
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
			<div class="p-3 rounded-lg border border-danger bg-danger-subtle text-text text-xs" role="alert">{error}</div>
		{/if}

		{#if loading}
			<LoadingState
				label={externalInstall
					? 'Fetching external package, verifying SHA-256 checksum, and performing static manifest check…'
					: 'Downloading package, verifying integrity & SHA-256 checksum, and generating preview…'}
			/>
		{:else if preview}
			<PluginTrustBadges
				kind={preview.manifest?.kind}
				state={preview.security?.state}
				source={preview.security?.source}
				verifiedSignature={preview.security?.signatureVerified}
			/>

			{#if needsExternalAck}
				<div class="p-3.5 rounded-lg border border-danger bg-danger-subtle text-text space-y-2" data-testid="external-warning-banner">
					<div class="font-semibold">{preview.security?.warning?.title ?? 'Unmonitored External Plugin'}</div>
					<p class="text-xs leading-relaxed">
						{preview.security?.warning?.message ?? 'External and custom plugins are not reviewed or monitored by iikiti for safety, security, or compatibility. Plugins execute inside the CMS PHP process with full application privileges. Only install or update this plugin if you trust the publisher and will actively monitor the repository yourself.'}
					</p>
					<label class="flex items-start gap-2 text-xs font-medium cursor-pointer pt-1">
						<input type="checkbox" bind:checked={acknowledgeSecurityWarning} data-testid="external-warning-ack" />
						<span>I understand this plugin is not monitored by iikiti, I trust the publisher, and I will monitor the repository myself.</span>
					</label>
				</div>
			{/if}

			{#if preview.primaryCategoryConflict}
				<div class="p-3 rounded-lg border border-danger bg-danger-subtle text-text text-sm space-y-1" role="alert" data-testid="primary-category-conflict-banner">
					<div class="font-semibold">Primary Category Conflict (Blocked)</div>
					<p class="text-xs">
						Primary category <code>{preview.primaryCategoryConflict.category}</code> is already claimed by installed plugin
						<strong>{preview.primaryCategoryConflict.pluginName}</strong> (<code>{preview.primaryCategoryConflict.plugin}</code>).
						Only one plugin may be installed per primary category.
					</p>
				</div>
			{/if}

			{#if (preview.categoryWarnings ?? []).length > 0}
				<div class="p-3 rounded-lg border border-warning bg-warning-subtle text-text text-sm space-y-1.5" data-testid="secondary-category-warnings-banner">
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

			<div class="flex flex-wrap gap-2 border-b border-border pb-2" role="tablist" aria-label="Plugin preview sections">
				<button
					type="button"
					id="prev-tab-security"
					role="tab"
					aria-selected={activeTab === 'security'}
					aria-controls="prev-panel-security"
					class={activeTab === 'security' ? 'admin-btn-primary admin-btn-sm' : 'admin-btn-ghost admin-btn-sm'}
					onclick={() => (activeTab = 'security')}
				>
					Security &amp; Trust
				</button>
				<button
					type="button"
					id="prev-tab-permissions"
					role="tab"
					aria-selected={activeTab === 'permissions'}
					aria-controls="prev-panel-permissions"
					class={activeTab === 'permissions' ? 'admin-btn-primary admin-btn-sm' : 'admin-btn-ghost admin-btn-sm'}
					onclick={() => (activeTab = 'permissions')}
				>
					Permissions ({Object.keys(preview.permissions ?? {}).length})
				</button>
				<button
					type="button"
					id="prev-tab-privacy"
					role="tab"
					aria-selected={activeTab === 'privacy'}
					aria-controls="prev-panel-privacy"
					class={activeTab === 'privacy' ? 'admin-btn-primary admin-btn-sm' : 'admin-btn-ghost admin-btn-sm'}
					onclick={() => (activeTab = 'privacy')}
				>
					Privacy, Outbound &amp; Audit
				</button>
				<button
					type="button"
					id="prev-tab-migrations"
					role="tab"
					aria-selected={activeTab === 'migrations'}
					aria-controls="prev-panel-migrations"
					class={activeTab === 'migrations' ? 'admin-btn-primary admin-btn-sm' : 'admin-btn-ghost admin-btn-sm'}
					onclick={() => (activeTab = 'migrations')}
				>
					DB Migrations ({preview.migrations?.pendingVersions?.length ?? 0})
				</button>
			</div>

			{#if activeTab === 'security'}
				<div id="prev-panel-security" role="tabpanel" aria-labelledby="prev-tab-security" class="space-y-3">
					<div class="grid grid-cols-2 gap-3 p-3 rounded-lg bg-surface-hover text-xs">
						<div><span class="text-text-muted">Source:</span> <strong>{preview.security?.source}</strong></div>
						<div><span class="text-text-muted">Review State:</span> <strong>{preview.security?.state}</strong></div>
						<div><span class="text-text-muted">Ed25519 Signature:</span> <strong>{preview.security?.signatureVerified ? 'Verified' : 'Not signed'}</strong></div>
						<div><span class="text-text-muted">Signed By:</span> <strong>{preview.security?.signedBy ?? '—'}</strong></div>
						<div class="col-span-2"><span class="text-text-muted">SHA-256:</span> <code class="break-all">{preview.security?.checksum ?? '—'}</code></div>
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

					{#if preview.externalSource}
						<div class="p-3 rounded-lg border border-border bg-surface-hover text-xs space-y-1.5" data-testid="external-source-details">
							<div class="font-semibold">External Source Details</div>
							{#if preview.externalSource.repoUrl}
								<div class="break-all"><span class="text-text-muted">Repository:</span> <code>{preview.externalSource.repoUrl}</code></div>
							{/if}
							<div><span class="text-text-muted">Resolved Ref:</span> <code>{preview.externalSource.resolvedRef ?? '—'}</code></div>
							{#if preview.externalSource.resolvedCommitSha}
								<div><span class="text-text-muted">Commit SHA:</span> <code>{preview.externalSource.resolvedCommitSha}</code></div>
							{/if}
							{#if preview.externalSource.blockedMajorVersion}
								<div class="text-warning">
									Major version <code>{preview.externalSource.blockedMajorVersion}</code> is available (excluded by your version policy).
								</div>
							{/if}
							{#if preview.externalSource.releaseNotes}
								<div class="pt-1">
									<div class="text-text-muted mb-1">Release Notes:</div>
									<pre class="p-2 rounded bg-surface border border-border text-xs whitespace-pre-wrap max-h-40 overflow-y-auto">{preview.externalSource.releaseNotes}</pre>
								</div>
							{/if}
						</div>
					{/if}

					{#if Object.keys(preview.manifest?.composerRequire ?? {}).length > 0}
						<div>
							<h4 class="font-medium mb-1 text-xs">Composer Packages</h4>
							<ul class="list-disc pl-5 text-xs">
								{#each Object.entries(preview.manifest.composerRequire) as [pkg, ver]}
									<li><code>{pkg}: {ver}</code></li>
								{/each}
							</ul>
						</div>
					{/if}
					{#if Object.keys(preview.manifest?.npmRequire ?? {}).length > 0}
						<div>
							<h4 class="font-medium mb-1 text-xs">npm / JS Packages</h4>
							<ul class="list-disc pl-5 text-xs">
								{#each Object.entries(preview.manifest.npmRequire) as [pkg, ver]}
									<li><code>{pkg}: {ver}</code></li>
								{/each}
							</ul>
						</div>
					{/if}
				</div>
			{:else if activeTab === 'permissions'}
				<div id="prev-panel-permissions" role="tabpanel" aria-labelledby="prev-tab-permissions" class="space-y-3">
					{#if Object.keys(preview.permissions ?? {}).length === 0}
						<p class="text-text-muted text-xs">No custom permissions declared.</p>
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
						<div class="p-3 rounded-lg border border-warning bg-warning-subtle text-text space-y-2">
							<div class="font-semibold">Action Conflicts Detected ({effectiveConflicts.length})</div>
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
				<div id="prev-panel-privacy" role="tabpanel" aria-labelledby="prev-tab-privacy" class="space-y-4">
					<div>
						<h4 class="font-semibold mb-1 text-xs">Privacy &amp; Cookies</h4>
						<p class="text-xs text-text-muted mb-2">
							Handles personal data: <strong>{preview.privacy?.handles_personal_data ? 'Yes' : 'No'}</strong>
						</p>
						{#if (preview.privacy?.cookies ?? []).length > 0}
							<table class="w-full text-xs border border-border rounded">
								<thead class="bg-surface-hover">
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
						<h4 class="font-semibold mb-1 text-xs">Declared Outbound Channels ({(preview.outboundChannels ?? []).length})</h4>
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
						<h4 class="font-semibold mb-1 text-xs">Declared Audit Actions ({(preview.auditActions ?? []).length})</h4>
						{#if (preview.auditActions ?? []).length === 0}
							<p class="text-xs text-text-muted">No custom audit actions declared in <code>plugin.json</code>.</p>
						{:else}
							<div class="flex flex-wrap gap-1.5">
								{#each preview.auditActions as action}
									<code class="px-2 py-0.5 rounded bg-surface-hover text-xs">{action}</code>
								{/each}
							</div>
						{/if}
					</div>
				</div>
			{:else if activeTab === 'migrations'}
				<div id="prev-panel-migrations" role="tabpanel" aria-labelledby="prev-tab-migrations" class="space-y-3">
					{#if preview.migrations?.staticOnly}
						<div class="p-3 rounded border border-border bg-surface-hover text-xs">
							External plugin migrations are listed statically (not executed during preview). Review the source repository before confirming.
						</div>
					{/if}
					{#if !preview.migrations?.autoRunEnabled}
						<div class="p-3 rounded border border-warning bg-warning-subtle text-text text-xs">
							<code>PLUGIN_MIGRATIONS_AUTO_RUN</code> is disabled. Pending migrations must be executed via CLI before activation.
						</div>
					{/if}
					{#if (preview.migrations?.pendingVersions ?? []).length === 0}
						<p class="text-text-muted text-xs">No pending database migrations.</p>
					{:else if preview.migrations?.staticOnly}
						<ul class="list-disc pl-5 text-xs font-mono">
							{#each preview.migrations.pendingVersions as file}
								<li>{file}</li>
							{/each}
						</ul>
					{:else}
						<p class="text-xs text-text-muted">
							Dry-run SQL preview ({preview.migrations.pendingVersions.length} pending version(s), {preview.migrations.totalStatements} SQL statement(s)):
						</p>
						{#each preview.migrations.pendingVersions as ver}
							<details open class="border border-border rounded-lg p-3">
								<summary class="cursor-pointer font-mono text-xs font-semibold">{ver}</summary>
								<pre class="mt-2 p-2 rounded bg-surface-hover text-xs overflow-x-auto">{(preview.migrations.statementsByVersion?.[ver] ?? []).join(';\n')};</pre>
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

		<div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-border">
			<div class="text-xs text-text-muted">
				{#if !loading && !submitting && disabledReason}
					{disabledReason}
				{/if}
			</div>
			<div class="flex items-center gap-2">
				<button type="button" class="admin-btn-secondary admin-btn-md" onclick={onClose} disabled={submitting}>
					Cancel
				</button>
				<button
					type="button"
					class="admin-btn-primary admin-btn-md disabled:opacity-50"
					onclick={confirmAction}
					disabled={!canConfirmPluginAction(preview, effectiveConflicts, forceConflicts, loading, submitting, acknowledgeSecurityWarning, mode)}
				>
					{#if submitting}
						Working…
					{:else if mode === 'update'}
						Confirm &amp; Update
					{:else if mode === 'enable'}
						Confirm &amp; Enable
					{:else}
						Confirm &amp; Install
					{/if}
				</button>
			</div>
		</div>
	</div>
</ModalDialog>
