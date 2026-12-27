<script lang="ts">
	import ModalDialog from '$components/ModalDialog.svelte';

	interface Props {
		api: any;
		externalSourcesEnabled?: boolean;
		onClose: () => void;
		onPreviewReady: (payload: {
			provider: 'git' | 'archive_upload';
			mode: 'install' | 'update';
			preview: any;
			source: Record<string, any>;
			credentials: Record<string, any> | null;
			stagedUploadId?: string | null;
		}) => void;
	}

	let { api, externalSourcesEnabled = true, onClose, onPreviewReady }: Props = $props();

	let tab: 'git' | 'zip' = $state('git');
	let submitting = $state(false);
	let error: string | null = $state(null);

	// Git form fields
	let repoUrl = $state('');
	let trackingMode: 'tag' | 'release' | 'branch' = $state('tag');
	let trackedRef = $state('');
	let versionPolicy: 'exclude_major' | 'patch_only' | 'all' | 'pinned' = $state('exclude_major');
	let allowPrerelease = $state(false);
	let subpath = $state('');
	let authType: 'none' | 'https_token' | 'ssh_key' = $state('none');
	let token = $state('');
	let username = $state('');
	let sshPrivateKey = $state('');
	let sshKnownHosts = $state('');

	// ZIP upload fields
	let selectedFile: File | null = $state(null);
	let zipMode: 'install' | 'update' = $state('install');

	const detectedHost = $derived.by(() => {
		const lower = repoUrl.toLowerCase();
		if (lower.includes('github.com')) return 'GitHub';
		if (lower.includes('gitlab')) return 'GitLab';
		if (lower.includes('bitbucket')) return 'Bitbucket';
		if (lower.includes('gitea') || lower.includes('forgejo') || lower.includes('codeberg.org')) return 'Gitea / Forgejo';
		return repoUrl.trim() ? 'Generic Git' : '';
	});

	function selectTab(next: 'git' | 'zip') {
		tab = next;
		error = null;
	}

	async function handleGitPreview() {
		error = null;
		if (!repoUrl.trim()) {
			error = 'Please enter a Git repository URL.';
			return;
		}
		submitting = true;
		try {
			const source = {
				repoUrl: repoUrl.trim(),
				trackingMode,
				trackedRef: trackedRef.trim() || null,
				versionPolicy,
				allowPrerelease,
				subpath: subpath.trim() || null,
				authType,
				sshKnownHosts: sshKnownHosts.trim() || null,
			};
			let credentials: Record<string, any> | null = null;
			if (authType === 'https_token' && token.trim()) {
				credentials = { authType, token: token.trim(), username: username.trim() || null };
			} else if (authType === 'ssh_key' && sshPrivateKey.trim()) {
				credentials = { authType, sshPrivateKey: sshPrivateKey.trim() };
			}

			const res = await api.request('/admin/plugins/external/preview', {
				method: 'POST',
				body: JSON.stringify({
					provider: 'git',
					mode: 'install',
					activate: true,
					sites: [],
					source,
					credentials,
				}),
			});
			onPreviewReady({
				provider: 'git',
				mode: 'install',
				preview: res?.result ?? res,
				source,
				credentials,
			});
		} catch (e: any) {
			const body = e?.body ?? e?.data ?? e?.response ?? null;
			error = body?.message ?? e?.message ?? 'Failed to preview Git repository.';
		} finally {
			submitting = false;
		}
	}

	async function handleZipUpload() {
		error = null;
		if (!selectedFile) {
			error = 'Please select a .zip plugin archive.';
			return;
		}
		submitting = true;
		try {
			const formData = new FormData();
			formData.append('archive', selectedFile);
			formData.append('mode', zipMode);

			const res = await api.request('/admin/plugins/external/upload', {
				method: 'POST',
				body: formData,
			});
			const preview = res?.preview ?? res?.result ?? res;
			onPreviewReady({
				provider: 'archive_upload',
				mode: zipMode,
				preview,
				source: { stagedUploadId: res?.stagedUploadId },
				credentials: null,
				stagedUploadId: res?.stagedUploadId,
			});
		} catch (e: any) {
			const body = e?.body ?? e?.data ?? e?.response ?? null;
			error = body?.message ?? e?.message ?? 'Failed to upload and preview archive.';
		} finally {
			submitting = false;
		}
	}
</script>

<ModalDialog
	title="Install External / Custom Plugin"
	width={680}
	closeable={!submitting}
	onClose={onClose}
>
	<div class="p-5 space-y-4 text-sm">
		<div class="p-3.5 rounded-lg border border-danger bg-danger-subtle text-text space-y-1">
			<div class="font-semibold">Security Warning: Unmonitored Plugin Source</div>
			<p class="text-xs leading-relaxed">
				External and custom plugins are not reviewed or monitored by iikiti for safety, security, or compatibility.
				Plugins execute inside the CMS PHP process with full application privileges. Only install or update this plugin
				if you trust the publisher and will actively monitor the repository yourself.
			</p>
		</div>

		{#if !externalSourcesEnabled}
			<div class="p-3 rounded-lg border border-warning bg-warning-subtle text-text text-xs" role="alert">
				External/custom plugin sources are disabled on this server. Set <code>PLUGIN_ALLOW_EXTERNAL_SOURCES=true</code> in the environment configuration to enable installation and updates.
			</div>
		{/if}

		{#if error}
			<div class="p-3 rounded-lg border border-danger bg-danger-subtle text-text text-xs" role="alert">{error}</div>
		{/if}

		<div class="flex gap-2 border-b border-border pb-2" role="tablist" aria-label="External plugin source type">
			<button
				type="button"
				id="ext-tab-git"
				role="tab"
				aria-selected={tab === 'git'}
				aria-controls="ext-panel-git"
				class={tab === 'git' ? 'admin-btn-primary admin-btn-sm' : 'admin-btn-ghost admin-btn-sm'}
				onclick={() => selectTab('git')}
				disabled={submitting}
			>
				Git Repository
			</button>
			<button
				type="button"
				id="ext-tab-zip"
				role="tab"
				aria-selected={tab === 'zip'}
				aria-controls="ext-panel-zip"
				class={tab === 'zip' ? 'admin-btn-primary admin-btn-sm' : 'admin-btn-ghost admin-btn-sm'}
				onclick={() => selectTab('zip')}
				disabled={submitting}
			>
				Upload ZIP Archive
			</button>
		</div>

		{#if tab === 'git'}
			<div id="ext-panel-git" role="tabpanel" aria-labelledby="ext-tab-git" class="space-y-3">
				<div>
					<label class="block text-xs font-medium mb-1" for="ext-git-url">
						Repository URL (HTTPS or SSH)
						{#if detectedHost}
							<span class="ml-2 px-1.5 py-0.5 rounded bg-surface-hover text-text-muted">{detectedHost}</span>
						{/if}
					</label>
					<input
						id="ext-git-url"
						type="text"
						spellcheck="false"
						class="admin-input admin-input-md w-full"
						placeholder="https://github.com/vendor/my-plugin.git"
						bind:value={repoUrl}
						disabled={submitting || !externalSourcesEnabled}
					/>
				</div>

				<div class="grid grid-cols-2 gap-3">
					<div>
						<label class="block text-xs font-medium mb-1" for="ext-git-mode">Tracking Mode</label>
						<select
							id="ext-git-mode"
							class="admin-input admin-input-md w-full"
							bind:value={trackingMode}
							disabled={submitting || !externalSourcesEnabled}
						>
							<option value="tag">SemVer Tags</option>
							<option value="release">Host Releases (GitHub/GitLab/Gitea)</option>
							<option value="branch">Branch</option>
						</select>
					</div>
					<div>
						<label class="block text-xs font-medium mb-1" for="ext-git-ref">
							{trackingMode === 'branch' ? 'Branch Name' : 'Tag Prefix (optional)'}
						</label>
						<input
							id="ext-git-ref"
							type="text"
							spellcheck="false"
							class="admin-input admin-input-md w-full"
							placeholder={trackingMode === 'branch' ? 'main' : 'v'}
							bind:value={trackedRef}
							disabled={submitting || !externalSourcesEnabled}
						/>
					</div>
				</div>

				{#if trackingMode !== 'branch'}
					<div>
						<label class="block text-xs font-medium mb-1" for="ext-version-policy">Update Version Policy</label>
						<select
							id="ext-version-policy"
							class="admin-input admin-input-md w-full"
							bind:value={versionPolicy}
							disabled={submitting || !externalSourcesEnabled}
						>
							<option value="exclude_major">Exclude major version changes (minor &amp; patch only)</option>
							<option value="patch_only">Patch updates only</option>
							<option value="all">All updates (including major)</option>
							<option value="pinned">Pinned (manual updates only)</option>
						</select>
						<label class="flex items-center gap-2 mt-2 text-xs">
							<input type="checkbox" bind:checked={allowPrerelease} disabled={submitting || !externalSourcesEnabled} />
							Include pre-release tags / releases
						</label>
					</div>
				{/if}

				<div>
					<label class="block text-xs font-medium mb-1" for="ext-subpath">Monorepo Subpath (optional)</label>
					<input
						id="ext-subpath"
						type="text"
						spellcheck="false"
						class="admin-input admin-input-md w-full"
						placeholder="packages/my-plugin"
						bind:value={subpath}
						disabled={submitting || !externalSourcesEnabled}
					/>
				</div>

				<div class="pt-2 border-t border-border space-y-2">
					<label class="block text-xs font-medium" for="ext-auth-type">Authentication (Private Repositories)</label>
					<select
						id="ext-auth-type"
						class="admin-input admin-input-md w-full"
						bind:value={authType}
						disabled={submitting || !externalSourcesEnabled}
					>
						<option value="none">Public HTTPS repository (no credentials)</option>
						<option value="https_token">HTTPS Personal Access / Deploy Token</option>
						<option value="ssh_key">SSH Deploy Key (unencrypted)</option>
					</select>

					{#if authType === 'https_token'}
						<div class="grid grid-cols-2 gap-3">
							<div>
								<label class="block text-xs text-text-muted mb-1" for="ext-auth-user">Username (optional)</label>
								<input
									id="ext-auth-user"
									type="text"
									spellcheck="false"
									class="admin-input admin-input-md w-full"
									placeholder="x-access-token"
									bind:value={username}
									disabled={submitting || !externalSourcesEnabled}
								/>
							</div>
							<div>
								<label class="block text-xs text-text-muted mb-1" for="ext-auth-token">Token / PAT</label>
								<input
									id="ext-auth-token"
									type="password"
									autocomplete="new-password"
									spellcheck="false"
									class="admin-input admin-input-md w-full"
									placeholder="ghp_... / glpat-..."
									bind:value={token}
									disabled={submitting || !externalSourcesEnabled}
								/>
							</div>
						</div>
					{:else if authType === 'ssh_key'}
						<div>
							<label class="block text-xs text-text-muted mb-1" for="ext-ssh-key">SSH Private Key (stored encrypted via SecretsApi)</label>
							<textarea
								id="ext-ssh-key"
								rows="4"
								spellcheck="false"
								class="admin-input admin-input-md w-full text-xs font-mono"
								placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"
								bind:value={sshPrivateKey}
								disabled={submitting || !externalSourcesEnabled}
							></textarea>
						</div>
						<div>
							<label class="block text-xs text-text-muted mb-1" for="ext-ssh-known-hosts">SSH known_hosts (optional — learned &amp; pinned on first connect if omitted)</label>
							<textarea
								id="ext-ssh-known-hosts"
								rows="2"
								spellcheck="false"
								class="admin-input admin-input-md w-full text-xs font-mono"
								bind:value={sshKnownHosts}
								disabled={submitting || !externalSourcesEnabled}
							></textarea>
						</div>
					{/if}
				</div>
			</div>
		{:else}
			<div id="ext-panel-zip" role="tabpanel" aria-labelledby="ext-tab-zip" class="space-y-3">
				<div>
					<label class="block text-xs font-medium mb-1" for="ext-zip-mode">Operation Mode</label>
					<select
						id="ext-zip-mode"
						class="admin-input admin-input-md w-full"
						bind:value={zipMode}
						disabled={submitting || !externalSourcesEnabled}
					>
						<option value="install">Install new plugin</option>
						<option value="update">Update existing plugin</option>
					</select>
				</div>
				<div>
					<label class="block text-xs font-medium mb-1" for="ext-zip-file">Custom Plugin Package (.zip)</label>
					<input
						id="ext-zip-file"
						type="file"
						accept=".zip,application/zip"
						class="admin-input admin-input-md w-full"
						disabled={submitting || !externalSourcesEnabled}
						onchange={(e: Event) => {
							const input = e.currentTarget as HTMLInputElement;
							selectedFile = input.files?.[0] ?? null;
						}}
					/>
					<p class="text-xs text-text-muted mt-1">
						The archive must contain a valid <code>plugin.json</code> at its root. External archives are inspected statically before you acknowledge the warning.
					</p>
				</div>
			</div>
		{/if}

		<div class="flex items-center justify-end gap-2 pt-3 border-t border-border">
			<button type="button" class="admin-btn-secondary admin-btn-md" onclick={onClose} disabled={submitting}>
				Cancel
			</button>
			<button
				type="button"
				class="admin-btn-primary admin-btn-md disabled:opacity-50"
				onclick={tab === 'git' ? handleGitPreview : handleZipUpload}
				disabled={submitting || !externalSourcesEnabled}
			>
				{submitting ? 'Verifying…' : 'Preview & Verify'}
			</button>
		</div>
	</div>
</ModalDialog>
