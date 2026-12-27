<script lang="ts">
	import { onMount } from 'svelte';
	import ModalDialog from '$components/ModalDialog.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import DateTime from '$components/DateTime.svelte';

	interface Props {
		api: any;
		slug: string;
		onClose: () => void;
		onSaved: (message: string) => void;
		onRequestUpdate?: (slug: string) => void;
	}

	let { api, slug, onClose, onSaved, onRequestUpdate }: Props = $props();

	let loading = $state(true);
	let saving = $state(false);
	let checking = $state(false);
	let error: string | null = $state(null);
	let statusFeedback: string | null = $state(null);
	let source: any = $state(null);

	let trackingMode = $state('tag');
	let trackedRef = $state('');
	let versionPolicy = $state('exclude_major');
	let allowPrerelease = $state(false);
	let authType: 'none' | 'https_token' | 'ssh_key' = $state('none');
	let newUsername = $state('');
	let newToken = $state('');
	let newSshKey = $state('');
	let sshKnownHosts = $state('');
	let clearCredentials = $state(false);

	async function load() {
		loading = true;
		error = null;
		try {
			const res = await api.request(`/admin/plugins/external/${encodeURIComponent(slug)}`);
			source = res?.result ?? res;
			trackingMode = source.trackingMode ?? 'tag';
			trackedRef = source.trackedRef ?? '';
			versionPolicy = source.versionPolicy ?? 'exclude_major';
			allowPrerelease = Boolean(source.allowPrerelease);
			authType = source.authType ?? 'none';
		} catch (e: any) {
			error = e?.body?.message ?? e?.message ?? 'Failed to load external plugin source.';
		} finally {
			loading = false;
		}
	}

	async function save() {
		saving = true;
		error = null;
		statusFeedback = null;
		try {
			const payload: Record<string, any> = {
				trackingMode,
				trackedRef: trackedRef.trim() || null,
				versionPolicy,
				allowPrerelease,
				authType: clearCredentials ? 'none' : authType,
				clearCredentials,
			};
			if (sshKnownHosts.trim()) {
				payload.sshKnownHosts = sshKnownHosts.trim();
			}
			if (!clearCredentials && authType === 'https_token' && newToken.trim()) {
				payload.credentials = {
					authType: 'https_token',
					username: newUsername.trim() || null,
					token: newToken.trim(),
				};
			} else if (!clearCredentials && authType === 'ssh_key' && newSshKey.trim()) {
				payload.credentials = {
					authType: 'ssh_key',
					sshPrivateKey: newSshKey.trim(),
				};
			}
			const res = await api.request(`/admin/plugins/external/${encodeURIComponent(slug)}`, {
				method: 'PUT',
				body: JSON.stringify(payload),
			});
			onSaved(res?.message ?? 'External source updated.');
		} catch (e: any) {
			error = e?.body?.message ?? e?.message ?? 'Failed to update external source.';
		} finally {
			saving = false;
		}
	}

	async function checkNow() {
		checking = true;
		error = null;
		statusFeedback = null;
		try {
			const res = await api.request(`/admin/plugins/external/${encodeURIComponent(slug)}/check-update`, {
				method: 'POST',
				body: JSON.stringify({}),
			});
			source = res?.result ?? source;
			statusFeedback = source?.hasUpdateAvailable
				? `Update available: ${source.latestAvailableVersion ?? source.latestAvailableCommitSha?.slice(0, 12) ?? ''} (${source.latestAvailableRef ?? ''}).`
				: 'Plugin is up to date under the current version policy.';
		} catch (e: any) {
			error = e?.body?.message ?? e?.message ?? 'Update check failed.';
		} finally {
			checking = false;
		}
	}

	onMount(load);
</script>

<ModalDialog
	title={`External Source: ${slug}`}
	width={600}
	closeable={!saving && !checking}
	onClose={onClose}
>
	<div class="p-5 space-y-4 text-sm">
		{#if source?.repoUrl}
			<p class="text-xs text-text-muted break-all">{source.repoUrl}</p>
		{/if}

		{#if error}
			<div class="p-3 rounded-lg border border-danger bg-danger-subtle text-text text-xs" role="alert">{error}</div>
		{/if}

		{#if statusFeedback}
			<div class="p-3 rounded-lg border border-border bg-surface-hover text-text text-xs" role="status">{statusFeedback}</div>
		{/if}

		{#if loading}
			<LoadingState label="Loading source configuration…" />
		{:else if source}
			<div class="p-3 rounded-lg bg-surface-hover text-xs space-y-1">
				<div><span class="text-text-muted">Provider:</span> <strong>{source.provider}</strong></div>
				<div><span class="text-text-muted">Installed Ref:</span> <code>{source.installedRef ?? '—'}</code></div>
				{#if source.installedCommitSha}
					<div><span class="text-text-muted">Installed Commit:</span> <code>{source.installedCommitSha.slice(0, 12)}</code></div>
				{/if}
				<div>
					<span class="text-text-muted">Last Checked:</span>
					{#if source.lastCheckedAt}
						<DateTime value={source.lastCheckedAt} />
					{:else}
						<span>Never</span>
					{/if}
				</div>
				{#if source.hasUpdateAvailable}
					<div class="text-text font-medium">
						Update available: {source.latestAvailableVersion ?? source.latestAvailableCommitSha?.slice(0, 12)} ({source.latestAvailableRef})
					</div>
				{/if}
				{#if source.blockedMajorVersion}
					<div class="text-warning">
						Major version <code>{source.blockedMajorVersion}</code> is available (excluded by your version policy).
					</div>
				{/if}
				{#if source.lastCheckError}
					<div class="text-text border-l-2 border-danger pl-2">Last error: {source.lastCheckError}</div>
				{/if}
			</div>

			{#if source.provider === 'git'}
				<div class="grid grid-cols-2 gap-3">
					<div>
						<label class="block text-xs font-medium mb-1" for="src-mode">Tracking Mode</label>
						<select id="src-mode" class="admin-input admin-input-md w-full" bind:value={trackingMode} disabled={saving}>
							<option value="tag">SemVer Tags</option>
							<option value="release">Host Releases</option>
							<option value="branch">Branch</option>
						</select>
					</div>
					<div>
						<label class="block text-xs font-medium mb-1" for="src-ref">{trackingMode === 'branch' ? 'Branch Name' : 'Tag Prefix'}</label>
						<input id="src-ref" type="text" spellcheck="false" class="admin-input admin-input-md w-full" bind:value={trackedRef} disabled={saving} />
					</div>
				</div>

				{#if trackingMode !== 'branch'}
					<div>
						<label class="block text-xs font-medium mb-1" for="src-policy">Update Version Policy</label>
						<select id="src-policy" class="admin-input admin-input-md w-full" bind:value={versionPolicy} disabled={saving}>
							<option value="exclude_major">Exclude major version changes</option>
							<option value="patch_only">Patch updates only</option>
							<option value="all">All updates (including major)</option>
							<option value="pinned">Pinned (manual updates only)</option>
						</select>
						<label class="flex items-center gap-2 mt-2 text-xs">
							<input type="checkbox" bind:checked={allowPrerelease} disabled={saving} />
							Include pre-release tags / releases
						</label>
					</div>
				{/if}

				<div class="pt-2 border-t border-border space-y-2">
					<label class="block text-xs font-medium" for="src-auth-type">
						Authentication ({source.hasCredentials ? `Configured: ${source.authType}` : 'None'})
					</label>
					<select id="src-auth-type" class="admin-input admin-input-md w-full" bind:value={authType} disabled={saving || clearCredentials}>
						<option value="none">None (public HTTPS)</option>
						<option value="https_token">HTTPS Personal Access / Deploy Token</option>
						<option value="ssh_key">SSH Deploy Key (unencrypted)</option>
					</select>

					{#if !clearCredentials && authType === 'https_token'}
						<div class="grid grid-cols-2 gap-3">
							<div>
								<label class="block text-xs text-text-muted mb-1" for="src-auth-user">Username (optional)</label>
								<input
									id="src-auth-user"
									type="text"
									spellcheck="false"
									class="admin-input admin-input-md w-full"
									placeholder="x-access-token"
									bind:value={newUsername}
									disabled={saving}
								/>
							</div>
							<div>
								<label class="block text-xs text-text-muted mb-1" for="src-auth-token">New HTTPS Token (blank keeps existing)</label>
								<input
									id="src-auth-token"
									type="password"
									autocomplete="new-password"
									spellcheck="false"
									class="admin-input admin-input-md w-full"
									bind:value={newToken}
									disabled={saving}
								/>
							</div>
						</div>
					{:else if !clearCredentials && authType === 'ssh_key'}
						<div>
							<label class="block text-xs text-text-muted mb-1" for="src-ssh-key">New SSH Private Key (blank keeps existing)</label>
							<textarea
								id="src-ssh-key"
								rows="3"
								spellcheck="false"
								class="admin-input admin-input-md w-full text-xs font-mono"
								bind:value={newSshKey}
								disabled={saving}
							></textarea>
						</div>
						<div>
							<label class="block text-xs text-text-muted mb-1" for="src-ssh-known-hosts">
								SSH known_hosts ({source.hasSshKnownHosts ? 'Pinned — enter to replace' : 'Not pinned yet'})
							</label>
							<textarea
								id="src-ssh-known-hosts"
								rows="2"
								spellcheck="false"
								class="admin-input admin-input-md w-full text-xs font-mono"
								bind:value={sshKnownHosts}
								disabled={saving}
							></textarea>
						</div>
					{/if}

					<label class="flex items-center gap-2 text-xs">
						<input type="checkbox" bind:checked={clearCredentials} disabled={saving} />
						Clear stored credentials and switch auth to none
					</label>
				</div>
			{/if}
		{/if}

		<div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-border">
			<div class="flex gap-2">
				{#if source?.provider === 'git'}
					<button type="button" class="admin-btn-secondary admin-btn-sm" onclick={checkNow} disabled={checking || saving}>
						{checking ? 'Checking…' : 'Check for Updates'}
					</button>
					{#if source.hasUpdateAvailable && onRequestUpdate}
						<button type="button" class="admin-btn-primary admin-btn-sm" onclick={() => onRequestUpdate(slug)} disabled={saving}>
							Review &amp; Update
						</button>
					{/if}
				{/if}
			</div>
			<div class="flex gap-2">
				<button type="button" class="admin-btn-secondary admin-btn-md" onclick={onClose} disabled={saving}>Close</button>
				{#if source?.provider === 'git'}
					<button type="button" class="admin-btn-primary admin-btn-md disabled:opacity-50" onclick={save} disabled={saving}>
						{saving ? 'Saving…' : 'Save Settings'}
					</button>
				{/if}
			</div>
		</div>
	</div>
</ModalDialog>
