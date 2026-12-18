<script lang="ts">
	interface DriverInfo {
		key: string;
		label: string;
		description: string;
		inputModes: string[];
		acceptedExtensions: string[];
	}

	let {
		drivers = [],
		redirectsPluginActive = false,
		submitting = false,
		onStage,
	}: {
		drivers: DriverInfo[];
		redirectsPluginActive: boolean;
		submitting: boolean;
		onStage: (payload: {
			driver: string;
			inputMode: 'upload' | 'remote_url';
			file?: File | null;
			remoteBaseUrl?: string;
			remoteEndpoint?: string;
			authBearer?: string;
			options: Record<string, unknown>;
		}) => void;
	} = $props();

	let selectedDriver = $state('wordpress_wxr');
	let inputMode = $state<'upload' | 'remote_url'>('upload');
	let file = $state<File | null>(null);
	let remoteBaseUrl = $state('');
	let remoteEndpoint = $state('/jsonapi/node/article');
	let authBearer = $state('');
	let bodyMode = $state('blocks');
	let downloadRemoteMedia = $state(false);
	let createRedirects = $state(true);
	let defaultStatus = $state('source');

	const currentDriver = $derived(drivers.find((d) => d.key === selectedDriver) ?? drivers[0]);

	function selectDriver(key: string) {
		selectedDriver = key;
		const info = drivers.find((d) => d.key === key);
		if (info && !info.inputModes.includes(inputMode)) {
			inputMode = (info.inputModes[0] as 'upload' | 'remote_url') ?? 'upload';
		}
	}

	function handleFileChange(event: Event) {
		const target = event.currentTarget as HTMLInputElement;
		file = target.files?.[0] ?? null;
	}

	function submit(event: Event) {
		event.preventDefault();
		onStage({
			driver: selectedDriver,
			inputMode,
			file,
			remoteBaseUrl,
			remoteEndpoint,
			authBearer,
			options: {
				bodyMode,
				downloadRemoteMedia,
				createRedirects,
				defaultStatus,
			},
		});
	}
</script>

<form class="imp-panel" onsubmit={submit}>
	<h2 class="imp-heading">1. Select Source &amp; Upload</h2>

	<div class="imp-driver-grid">
		{#each drivers as d (d.key)}
			<button
				type="button"
				class="imp-driver-card"
				class:active={selectedDriver === d.key}
				onclick={() => selectDriver(d.key)}
			>
				<strong>{d.label}</strong>
				<span>{d.description}</span>
				<small>Extensions: {d.acceptedExtensions.map((e) => '.' + e).join(', ')}</small>
			</button>
		{/each}
	</div>

	{#if currentDriver && currentDriver.inputModes.length > 1}
		<div class="imp-row">
			<label>
				<input type="radio" name="inputMode" value="upload" bind:group={inputMode} />
				Upload exported file / ZIP
			</label>
			<label>
				<input type="radio" name="inputMode" value="remote_url" bind:group={inputMode} />
				Pull live JSON:API URL
			</label>
		</div>
	{/if}

	{#if inputMode === 'upload'}
		<div class="imp-field">
			<label for="imp-file">Source file ({currentDriver?.acceptedExtensions.map((e) => '.' + e).join(', ') ?? ''})</label>
			<input
				id="imp-file"
				type="file"
				accept={currentDriver?.acceptedExtensions.map((e) => '.' + e).join(',')}
				onchange={handleFileChange}
				required
			/>
		</div>
	{:else}
		<div class="imp-field">
			<label for="imp-url">Drupal Base URL (HTTPS)</label>
			<input id="imp-url" type="url" bind:value={remoteBaseUrl} placeholder="https://legacy.example.com" required />
		</div>
		<div class="imp-field">
			<label for="imp-endpoint">JSON:API Endpoint Path</label>
			<input id="imp-endpoint" type="text" bind:value={remoteEndpoint} placeholder="/jsonapi/node/article" />
		</div>
		<div class="imp-field">
			<label for="imp-token">Bearer Token (optional, encrypted &amp; wiped after import)</label>
			<input id="imp-token" type="password" bind:value={authBearer} autocomplete="off" />
		</div>
	{/if}

	<div class="imp-options">
		<div class="imp-field">
			<label for="imp-body-mode">Body conversion</label>
			<select id="imp-body-mode" bind:value={bodyMode}>
				<option value="blocks">Structured blocks (headings, images, text)</option>
				<option value="single_text">Single text block</option>
			</select>
		</div>
		<div class="imp-field">
			<label for="imp-status">Initial content status</label>
			<select id="imp-status" bind:value={defaultStatus}>
				<option value="source">Preserve source status</option>
				<option value="draft">Force draft</option>
				<option value="published">Force published</option>
			</select>
		</div>
		<label class="imp-check">
			<input type="checkbox" bind:checked={downloadRemoteMedia} />
			Download remote HTTPS media into DAM
		</label>
		<label class="imp-check">
			<input type="checkbox" bind:checked={createRedirects} />
			Generate 301 redirects for legacy URLs
			{#if !redirectsPluginActive}
				<small class="imp-warn">(iikiti-redirects not active on this site)</small>
			{/if}
		</label>
	</div>

	<div class="imp-actions">
		<button type="submit" class="imp-btn-primary" disabled={submitting}>
			{submitting ? 'Inspecting…' : 'Stage & Inspect Source'}
		</button>
	</div>
</form>

<style>
	.imp-panel { display: grid; gap: 1rem; }
	.imp-heading { margin: 0; font-size: 1.15rem; }
	.imp-driver-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 0.75rem; }
	.imp-driver-card {
		display: grid; gap: 0.35rem; text-align: left; padding: 0.85rem;
		border: 1px solid #d1d5db; border-radius: 8px; background: #fff; cursor: pointer;
	}
	.imp-driver-card.active { border-color: #2563eb; background: #eff6ff; }
	.imp-driver-card span { font-size: 0.85rem; color: #4b5563; }
	.imp-driver-card small { font-size: 0.75rem; color: #6b7280; }
	.imp-row { display: flex; gap: 1.5rem; }
	.imp-options { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 0.75rem; align-items: end; }
	.imp-field { display: grid; gap: 0.3rem; }
	.imp-field input, .imp-field select { padding: 0.5rem; border: 1px solid #d1d5db; border-radius: 6px; }
	.imp-check { display: flex; gap: 0.5rem; align-items: center; font-size: 0.9rem; }
	.imp-warn { color: #b45309; }
	.imp-actions { display: flex; justify-content: flex-end; gap: 0.75rem; }
	.imp-btn-primary {
		padding: 0.55rem 1rem; border: none; border-radius: 6px;
		background: #2563eb; color: #fff; font-weight: 600; cursor: pointer;
	}
	.imp-btn-primary:disabled { opacity: 0.6; cursor: not-allowed; }
</style>
