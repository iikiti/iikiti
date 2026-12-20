<script lang="ts">
	import { onMount } from 'svelte';

	interface ApiClientLike {
		get: (path: string) => Promise<any>;
		post: (path: string, body?: unknown) => Promise<any>;
		patch: (path: string, body?: unknown) => Promise<any>;
		delete: (path: string) => Promise<any>;
	}

	interface FontSubset {
		name: string;
		unicodeRange: string;
		bytes: number;
		glyphCount: number;
		url: string;
	}

	interface FontVariant {
		id: string;
		originalFilename: string;
		sourceFormat: string;
		postscriptName: string;
		subfamilyName: string;
		weight: string;
		style: string;
		stretch: string;
		isVariable: boolean;
		axes: Array<{ tag: string; min: number; default: number; max: number }>;
		fullBytes: number;
		fullUrl: string | null;
		preload: boolean;
		subsets: FontSubset[];
		pageSubsetCount: number;
	}

	interface FontFamilyRecord {
		id: number;
		scopeType: string;
		scopeId: number;
		slug: string;
		familyName: string;
		category: string;
		fallbackStack: string[];
		fontDisplay: string;
		subsetMode: string;
		active: boolean;
		variants: FontVariant[];
		updatedAt: string | null;
	}

	let { api }: { api?: ApiClientLike } = $props();

	let loading = $state(true);
	let uploading = $state(false);
	let error = $state('');
	let notice = $state('');
	let siteId = $state(0);
	let isAdmin = $state(false);
	let pyftsubsetAvailable = $state(false);
	let families = $state<FontFamilyRecord[]>([]);

	let uploadScopeType = $state<'site' | 'global'>('site');
	let uploadFontDisplay = $state('swap');
	let uploadSubsetMode = $state('unicode_range');
	let uploadFamilyName = $state('');
	let selectedFiles = $state<File[]>([]);
	let fileInput = $state<HTMLInputElement | null>(null);

	let busyFamilyIds = $state<Record<number, boolean>>({});
	let busyVariantIds = $state<Record<string, boolean>>({});

	let confirmDialog = $state<HTMLDialogElement | null>(null);
	let pendingDelete = $state<
		| { kind: 'family'; family: FontFamilyRecord }
		| { kind: 'variant'; family: FontFamilyRecord; variant: FontVariant }
		| null
	>(null);

	function formatBytes(bytes: number): string {
		if (bytes < 1024) return `${bytes} B`;
		if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
		return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
	}

	function extractError(err: unknown, fallback: string): string {
		if (err && typeof err === 'object') {
			const body = (err as any).body;
			if (body && typeof body.error === 'string' && body.error) return body.error;
			if (typeof (err as any).message === 'string' && (err as any).message) return (err as any).message;
		}
		return fallback;
	}

	async function loadFonts() {
		if (!api) {
			error = 'Admin API client is unavailable.';
			loading = false;
			return;
		}
		loading = true;
		error = '';
		try {
			const data = await api.get('/admin/fonts');
			siteId = Number(data?.siteId ?? 0);
			isAdmin = Boolean(data?.isAdmin);
			pyftsubsetAvailable = Boolean(data?.pyftsubsetAvailable);
			families = Array.isArray(data?.families) ? data.families : [];
		} catch (e) {
			error = extractError(e, 'Unable to load web fonts.');
		} finally {
			loading = false;
		}
	}

	onMount(loadFonts);

	function handleFilePick(e: Event) {
		const input = e.currentTarget as HTMLInputElement;
		selectedFiles = input.files ? Array.from(input.files) : [];
	}

	async function handleUpload(e: Event) {
		e.preventDefault();
		if (!api) {
			error = 'Admin API client is unavailable.';
			return;
		}
		if (selectedFiles.length === 0) {
			error = 'Select one or more WOFF2, TTF, OTF, WOFF, or ZIP font files.';
			return;
		}
		uploading = true;
		error = '';
		notice = '';
		try {
			const form = new FormData();
			form.append('scopeType', isAdmin ? uploadScopeType : 'site');
			form.append('scopeId', uploadScopeType === 'global' && isAdmin ? '0' : String(siteId));
			form.append('fontDisplay', uploadFontDisplay);
			form.append('subsetMode', uploadSubsetMode);
			if (uploadFamilyName.trim()) form.append('familyName', uploadFamilyName.trim());
			for (const file of selectedFiles) {
				form.append('files[]', file);
			}
			const data = await api.post('/admin/fonts/upload', form);
			notice = `Uploaded and detected ${data?.detectedVariants ?? 0} font variant(s).`;
			selectedFiles = [];
			uploadFamilyName = '';
			if (fileInput) fileInput.value = '';
			await loadFonts();
		} catch (err) {
			error = extractError(err, 'Upload failed.');
		} finally {
			uploading = false;
		}
	}

	async function patchFamily(family: FontFamilyRecord, patch: Record<string, unknown>) {
		if (!api || busyFamilyIds[family.id]) return;
		busyFamilyIds = { ...busyFamilyIds, [family.id]: true };
		error = '';
		notice = '';
		try {
			const data = await api.patch(`/admin/fonts/${family.id}`, patch);
			families = families.map((f) => (f.id === family.id ? data : f));
			notice = `Updated "${family.familyName}".`;
		} catch (err) {
			error = extractError(err, 'Update failed.');
		} finally {
			const next = { ...busyFamilyIds };
			delete next[family.id];
			busyFamilyIds = next;
		}
	}

	async function reprocessFamily(family: FontFamilyRecord) {
		if (!api || busyFamilyIds[family.id]) return;
		busyFamilyIds = { ...busyFamilyIds, [family.id]: true };
		error = '';
		notice = '';
		try {
			const data = await api.post(`/admin/fonts/${family.id}/reprocess`);
			families = families.map((f) => (f.id === family.id ? data : f));
			notice = `Rebuilt subsets for "${family.familyName}".`;
		} catch (err) {
			error = extractError(err, 'Reprocess failed.');
		} finally {
			const next = { ...busyFamilyIds };
			delete next[family.id];
			busyFamilyIds = next;
		}
	}

	function requestDeleteFamily(family: FontFamilyRecord) {
		pendingDelete = { kind: 'family', family };
		confirmDialog?.showModal();
	}

	function requestDeleteVariant(family: FontFamilyRecord, variant: FontVariant) {
		pendingDelete = { kind: 'variant', family, variant };
		confirmDialog?.showModal();
	}

	function cancelDelete() {
		confirmDialog?.close();
		pendingDelete = null;
	}

	async function confirmDeleteAction() {
		const target = pendingDelete;
		confirmDialog?.close();
		pendingDelete = null;
		if (!api || !target) return;

		error = '';
		notice = '';
		if (target.kind === 'family') {
			const family = target.family;
			busyFamilyIds = { ...busyFamilyIds, [family.id]: true };
			try {
				await api.delete(`/admin/fonts/${family.id}`);
				families = families.filter((f) => f.id !== family.id);
				notice = `Deleted "${family.familyName}".`;
			} catch (err) {
				error = extractError(err, 'Delete failed.');
			} finally {
				const next = { ...busyFamilyIds };
				delete next[family.id];
				busyFamilyIds = next;
			}
		} else {
			const { family, variant } = target;
			busyVariantIds = { ...busyVariantIds, [variant.id]: true };
			try {
				const data = await api.delete(`/admin/fonts/${family.id}/variants/${variant.id}`);
				families = families.map((f) => (f.id === family.id ? data : f));
				notice = `Removed variant "${variant.subfamilyName}" from "${family.familyName}".`;
			} catch (err) {
				error = extractError(err, 'Delete failed.');
			} finally {
				const next = { ...busyVariantIds };
				delete next[variant.id];
				busyVariantIds = next;
			}
		}
	}
</script>

<div class="iikiti-fonts-admin">
	<header class="iikiti-fonts-header">
		<div>
			<h1>Self-Hosted Web Fonts</h1>
			<p class="iikiti-fonts-sub">
				GDPR-safe, CSP-compliant typography served from <code>/plugin-assets/iikiti-fonts/</code> with zero external CDN requests.
			</p>
		</div>
		<span class="iikiti-fonts-badge" class:ok={pyftsubsetAvailable}>
			{pyftsubsetAvailable ? 'pyftsubset Ready' : 'pyftsubset Unavailable (WOFF2 full only)'}
		</span>
	</header>

	{#if error}
		<div class="iikiti-fonts-alert error" role="alert">{error}</div>
	{/if}
	{#if notice}
		<div class="iikiti-fonts-alert ok" role="status" aria-live="polite">{notice}</div>
	{/if}

	<form class="iikiti-fonts-upload" onsubmit={handleUpload}>
		<h2>Upload Fonts</h2>
		<p>Accepts <code>.woff2</code>, <code>.ttf</code>, <code>.otf</code>, <code>.woff</code>, or <code>.zip</code> font packs (max 10 MB/file, 50 files / 50 MB/ZIP). Families, weights, styles, and variable axes are auto-detected.</p>
		<div class="iikiti-fonts-upload-grid">
			<label>
				Files
				<input bind:this={fileInput} type="file" multiple accept=".woff2,.ttf,.otf,.woff,.zip" onchange={handleFilePick} />
			</label>
			<label>
				Family Override (optional)
				<input type="text" bind:value={uploadFamilyName} placeholder="Auto-detect from font tables" />
			</label>
			<label>
				font-display
				<select bind:value={uploadFontDisplay}>
					<option value="swap">swap</option>
					<option value="optional">optional</option>
					<option value="fallback">fallback</option>
					<option value="block">block</option>
					<option value="auto">auto</option>
				</select>
			</label>
			<label>
				Subsetting Mode
				<select bind:value={uploadSubsetMode}>
					<option value="unicode_range">unicode-range (Recommended)</option>
					<option value="page_exact">page_exact (Opt-in async micro-subsets)</option>
					<option value="full">full (No splitting)</option>
				</select>
			</label>
			{#if isAdmin}
				<label>
					Scope
					<select bind:value={uploadScopeType}>
						<option value="site">Current Site (#{siteId})</option>
						<option value="global">Global (All Sites)</option>
					</select>
				</label>
			{/if}
		</div>
		<button type="submit" class="iikiti-fonts-btn primary" disabled={uploading || selectedFiles.length === 0}>
			{uploading ? 'Processing & Subsetting…' : `Upload ${selectedFiles.length || ''} Font File(s)`}
		</button>
	</form>

	{#if loading}
		<p role="status" aria-live="polite">Loading self-hosted fonts…</p>
	{:else if families.length === 0}
		<p class="iikiti-fonts-empty">No self-hosted font families uploaded yet.</p>
	{:else}
		<div class="iikiti-fonts-list">
			{#each families as family (family.id)}
				{@const familyBusy = Boolean(busyFamilyIds[family.id])}
				<section class="iikiti-fonts-card" aria-busy={familyBusy}>
					<div class="iikiti-fonts-card-head">
						<div>
							<h3>{family.familyName}</h3>
							<span class="iikiti-fonts-meta">
								<code>{family.slug}</code> · {family.category} · scope: {family.scopeType}{family.scopeId ? ` #${family.scopeId}` : ''} · {family.variants.length} variant(s)
							</span>
						</div>
						<div class="iikiti-fonts-controls">
							<select
								aria-label={`font-display for ${family.familyName}`}
								value={family.fontDisplay}
								disabled={familyBusy}
								onchange={(e) => patchFamily(family, { fontDisplay: (e.currentTarget as HTMLSelectElement).value })}
							>
								<option value="swap">swap</option>
								<option value="optional">optional</option>
								<option value="fallback">fallback</option>
								<option value="block">block</option>
								<option value="auto">auto</option>
							</select>
							<select
								aria-label={`Subset mode for ${family.familyName}`}
								value={family.subsetMode}
								disabled={familyBusy}
								onchange={(e) => patchFamily(family, { subsetMode: (e.currentTarget as HTMLSelectElement).value })}
							>
								<option value="unicode_range">unicode_range</option>
								<option value="page_exact">page_exact</option>
								<option value="full">full</option>
							</select>
							<button
								type="button"
								class="iikiti-fonts-btn"
								disabled={familyBusy}
								aria-label={`Rebuild subsets for ${family.familyName}`}
								onclick={() => reprocessFamily(family)}
							>
								{familyBusy ? 'Working…' : 'Rebuild Subsets'}
							</button>
							<button
								type="button"
								class="iikiti-fonts-btn danger"
								disabled={familyBusy}
								aria-label={`Delete font family ${family.familyName}`}
								onclick={() => requestDeleteFamily(family)}
							>
								Delete
							</button>
						</div>
					</div>
					<table class="iikiti-fonts-table">
						<thead>
							<tr>
								<th scope="col">Variant</th>
								<th scope="col">Weight / Style</th>
								<th scope="col">Format</th>
								<th scope="col">Full Size</th>
								<th scope="col">Subsets</th>
								<th scope="col">Preload</th>
								<th scope="col"><span class="sr-only">Actions</span></th>
							</tr>
						</thead>
						<tbody>
							{#each family.variants as variant (variant.id)}
								{@const variantBusy = familyBusy || Boolean(busyVariantIds[variant.id])}
								<tr>
									<td>
										{variant.subfamilyName}
										{#if variant.isVariable}
											<span class="iikiti-fonts-pill">Variable</span>
										{/if}
										<div class="iikiti-fonts-file">{variant.originalFilename}</div>
									</td>
									<td>{variant.weight} / {variant.style}</td>
									<td>{variant.sourceFormat.toUpperCase()}</td>
									<td>{formatBytes(variant.fullBytes)}</td>
									<td>
										{#if variant.subsets.length > 0}
											{variant.subsets.length} slice(s) ({formatBytes(variant.subsets.reduce((sum, s) => sum + s.bytes, 0))})
										{:else}
											—
										{/if}
										{#if variant.pageSubsetCount > 0}
											<div class="iikiti-fonts-file">{variant.pageSubsetCount} page-exact cached</div>
										{/if}
									</td>
									<td>
										<input
											type="checkbox"
											aria-label={`Preload ${family.familyName} ${variant.subfamilyName} (${variant.weight} ${variant.style})`}
											checked={variant.preload}
											disabled={variantBusy}
											onchange={(e) =>
												patchFamily(family, {
													variants: [{ id: variant.id, preload: (e.currentTarget as HTMLInputElement).checked }],
												})}
										/>
									</td>
									<td>
										<button
											type="button"
											class="iikiti-fonts-btn small danger"
											disabled={variantBusy}
											aria-label={`Remove ${family.familyName} ${variant.subfamilyName}`}
											onclick={() => requestDeleteVariant(family, variant)}
										>
											Remove
										</button>
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</section>
			{/each}
		</div>
	{/if}

	<dialog bind:this={confirmDialog} class="iikiti-fonts-dialog" aria-labelledby="iikiti-fonts-confirm-title">
		<h2 id="iikiti-fonts-confirm-title">Confirm Removal</h2>
		{#if pendingDelete?.kind === 'family'}
			<p>Delete font family <strong>{pendingDelete.family.familyName}</strong> and all unshared stored WOFF2 assets?</p>
		{:else if pendingDelete?.kind === 'variant'}
			<p>Remove variant <strong>{pendingDelete.variant.subfamilyName}</strong> from <strong>{pendingDelete.family.familyName}</strong>?</p>
		{/if}
		<div class="iikiti-fonts-dialog-actions">
			<button type="button" class="iikiti-fonts-btn" onclick={cancelDelete}>Cancel</button>
			<button type="button" class="iikiti-fonts-btn danger" onclick={confirmDeleteAction}>Confirm Delete</button>
		</div>
	</dialog>
</div>

<style>
	.iikiti-fonts-admin { max-width: 1100px; margin: 0 auto; padding: 1.5rem; display: flex; flex-direction: column; gap: 1.25rem; color: var(--text, inherit); }
	.iikiti-fonts-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap; }
	.iikiti-fonts-header h1 { margin: 0; font-size: 1.5rem; }
	.iikiti-fonts-sub { margin: 0.25rem 0 0; color: var(--text-muted, inherit); font-size: 0.9rem; }
	.iikiti-fonts-badge { font-size: 0.8rem; padding: 0.25rem 0.65rem; border-radius: 999px; background: var(--warning-bg, #fef3c7); color: var(--warning-text, #92400e); font-weight: 600; }
	.iikiti-fonts-badge.ok { background: var(--success-bg, #d1fae5); color: var(--success-text, #065f46); }
	.iikiti-fonts-alert { padding: 0.75rem 1rem; border-radius: 0.5rem; font-size: 0.9rem; }
	.iikiti-fonts-alert.error { background: var(--danger-bg, #fee2e2); color: var(--danger-text, #991b1b); }
	.iikiti-fonts-alert.ok { background: var(--success-bg, #d1fae5); color: var(--success-text, #065f46); }
	.iikiti-fonts-upload, .iikiti-fonts-card { border: 1px solid var(--border, #d1d5db); border-radius: 0.75rem; padding: 1rem 1.25rem; background: var(--surface, transparent); }
	.iikiti-fonts-upload h2 { margin: 0 0 0.25rem; font-size: 1.1rem; }
	.iikiti-fonts-upload p { margin: 0 0 0.75rem; font-size: 0.875rem; color: var(--text-muted, inherit); }
	.iikiti-fonts-upload-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 0.75rem; margin-bottom: 0.75rem; }
	.iikiti-fonts-upload-grid label { display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.82rem; font-weight: 600; }
	.iikiti-fonts-card-head { display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; margin-bottom: 0.75rem; }
	.iikiti-fonts-card-head h3 { margin: 0; font-size: 1.15rem; }
	.iikiti-fonts-meta { font-size: 0.82rem; color: var(--text-muted, inherit); }
	.iikiti-fonts-controls { display: flex; gap: 0.5rem; flex-wrap: wrap; align-items: center; }
	.iikiti-fonts-table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
	.iikiti-fonts-table th, .iikiti-fonts-table td { text-align: left; padding: 0.45rem 0.5rem; border-top: 1px solid var(--border, #e5e7eb); }
	.iikiti-fonts-file { font-size: 0.75rem; color: var(--text-muted, inherit); }
	.iikiti-fonts-pill { display: inline-block; margin-left: 0.4rem; padding: 0.1rem 0.4rem; font-size: 0.7rem; border-radius: 999px; background: var(--accent-subtle, #e0e7ff); color: var(--accent-text, #3730a3); }
	.iikiti-fonts-btn { padding: 0.4rem 0.75rem; border-radius: 0.4rem; border: 1px solid var(--border, #cbd5e1); background: var(--surface, transparent); color: inherit; cursor: pointer; font-size: 0.85rem; }
	.iikiti-fonts-btn:focus-visible, .iikiti-fonts-admin select:focus-visible, .iikiti-fonts-admin input:focus-visible { outline: 2px solid var(--focus, #0759a5); outline-offset: 2px; }
	.iikiti-fonts-btn.primary { background: var(--accent, #165b4a); color: var(--on-accent, #fff); border-color: var(--accent, #165b4a); }
	.iikiti-fonts-btn.danger { color: var(--danger, #b91c1c); border-color: var(--danger-border, #fca5a5); }
	.iikiti-fonts-btn.small { padding: 0.2rem 0.5rem; font-size: 0.78rem; }
	.iikiti-fonts-dialog { border: 1px solid var(--border, #cbd5e1); border-radius: 0.75rem; padding: 1.25rem; max-width: 420px; background: var(--surface, #fff); color: var(--text, #111827); }
	.iikiti-fonts-dialog::backdrop { background: rgba(0, 0, 0, 0.45); }
	.iikiti-fonts-dialog-actions { display: flex; justify-content: flex-end; gap: 0.5rem; margin-top: 1rem; }
	.sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
</style>
