<script lang="ts">
	import { onMount } from 'svelte';
	import type { BlueprintTourStep } from '../lib/blueprintTours';
	import { startBlueprintAdminTour } from '../lib/blueprintTours';

	export interface BlueprintPluginInfo {
		slug: string;
		name: string;
		installed: boolean;
		activeByDefault: boolean;
	}

	export interface BlueprintItem {
		slug: string;
		name: string;
		tagline: string;
		description: string;
		category: string;
		icon: string;
		recommendedPlugins: BlueprintPluginInfo[];
		highlights: string[];
		recordCounts: Record<string, number>;
		adminTourId: string;
		editorTourId: string;
		tourStepsAdmin?: BlueprintTourStep[];
	}

	export interface ProvisionResult {
		siteId: string;
		siteName: string;
		domain: string;
		blueprintSlug: string;
		importedCounts: Record<string, number>;
		activatedPlugins: string[];
		skippedPlugins: Array<{ slug: string; reason: string }>;
		warnings: Array<{ message: string; details: Record<string, unknown> }>;
		editorUrl: string;
		adminTourId: string;
	}

	interface Props {
		api: any;
		blueprints: BlueprintItem[];
		onClose: () => void;
		onCreated: (result: ProvisionResult, blueprint: BlueprintItem) => void;
	}

	let { api, blueprints, onClose, onCreated }: Props = $props();

	let dialogEl: HTMLElement | undefined = $state();
	let step = $state<1 | 2 | 3>(1);
	let selectedSlug = $state<string>('');
	let siteName = $state<string>('');
	let domain = $state<string>('');
	let selectedPlugins = $state<string[]>([]);
	let submitting = $state(false);
	let error = $state<string | null>(null);
	let result = $state<ProvisionResult | null>(null);

	const selectedBlueprint = $derived(blueprints.find((b) => b.slug === selectedSlug) ?? null);
	// Mirrors UriHelper::isValidHost() for hostnames (multi-label, punycode TLDs, single-label intranet hosts, IPv4, localhost).
	const HOST_REGEX =
		/^(?=.{1,253}$)(?:(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})\.?|[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?|(?:\d{1,3}\.){3}\d{1,3})$/i;
	const domainValid = $derived(HOST_REGEX.test(domain.trim()));
	const safeEditorUrl = $derived(result?.editorUrl && /^https?:\/\//i.test(result.editorUrl) ? result.editorUrl : null);

	$effect(() => {
		if (!selectedSlug && blueprints.length > 0) {
			chooseBlueprint(blueprints[0].slug);
		}
	});

	onMount(() => {
		const previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
		dialogEl?.focus();

		const handleKeydown = (event: KeyboardEvent) => {
			if (event.key === 'Escape' && !submitting) {
				event.preventDefault();
				onClose();
				return;
			}
			if (event.key === 'Tab' && dialogEl) {
				const focusables = dialogEl.querySelectorAll<HTMLElement>(
					'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
				);
				if (focusables.length === 0) return;
				const first = focusables[0];
				const last = focusables[focusables.length - 1];
				if (event.shiftKey && document.activeElement === first) {
					event.preventDefault();
					last.focus();
				} else if (!event.shiftKey && document.activeElement === last) {
					event.preventDefault();
					first.focus();
				}
			}
		};

		window.addEventListener('keydown', handleKeydown);
		return () => {
			window.removeEventListener('keydown', handleKeydown);
			previousFocus?.focus();
		};
	});

	function chooseBlueprint(slug: string): void {
		selectedSlug = slug;
		const bp = blueprints.find((b) => b.slug === slug);
		if (bp) {
			selectedPlugins = bp.recommendedPlugins.filter((p) => p.installed && p.activeByDefault !== false).map((p) => p.slug);
		}
		error = null;
	}

	function togglePlugin(slug: string, checked: boolean): void {
		if (checked) {
			selectedPlugins = [...new Set([...selectedPlugins, slug])];
		} else {
			selectedPlugins = selectedPlugins.filter((s) => s !== slug);
		}
	}

	function formatCounts(counts: Record<string, number>): string {
		return Object.entries(counts)
			.map(([k, v]) => `${v} ${k}`)
			.join(' · ');
	}

	function goBack(): void {
		error = null;
		step = 1;
	}

	async function provisionSite(): Promise<void> {
		if (!selectedBlueprint || !siteName.trim() || !domainValid || submitting) {
			return;
		}
		submitting = true;
		error = null;
		try {
			const response = (await api.request(`/admin/site-blueprints/${encodeURIComponent(selectedBlueprint.slug)}/create-site`, {
				method: 'POST',
				body: JSON.stringify({
					name: siteName.trim(),
					domain: domain.trim().toLowerCase(),
					plugins: selectedPlugins,
				}),
			})) as ProvisionResult;
			result = response;
			step = 3;
			onCreated(response, selectedBlueprint);
		} catch (e: any) {
			error = e?.message ?? 'Failed to create site from blueprint.';
		} finally {
			submitting = false;
		}
	}

	function launchAdminTour(): void {
		if (!selectedBlueprint || !result) {
			return;
		}
		const bp = selectedBlueprint;
		const editorUrl = safeEditorUrl ?? undefined;
		onClose();
		startBlueprintAdminTour(bp, editorUrl);
	}

	function handleBackdropClick(event: MouseEvent): void {
		if (event.target === event.currentTarget && !submitting) {
			onClose();
		}
	}
</script>

<!-- svelte-ignore a11y_click_events_have_key_events -->
<!-- svelte-ignore a11y_no_static_element_interactions -->
<div
	class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
	onclick={handleBackdropClick}
>
	<div
		bind:this={dialogEl}
		tabindex="-1"
		role="dialog"
		aria-modal="true"
		aria-labelledby="blueprint-wizard-title"
		class="flex max-h-[90vh] w-full max-w-4xl flex-col overflow-hidden rounded-xl border border-border bg-surface shadow-xl focus:outline-none"
	>
		<header class="flex items-center justify-between border-b border-border px-6 py-4">
			<div>
				<h2 id="blueprint-wizard-title" class="text-lg font-semibold text-text">Create Site from Blueprint</h2>
				<p class="text-xs text-text-muted">
					Step {step} of 3 — {step === 1 ? 'Choose a starter blueprint' : step === 2 ? 'Configure your site' : 'Ready to launch'}
				</p>
			</div>
			<button
				type="button"
				class="admin-btn admin-btn-ghost admin-btn-icon"
				aria-label="Close wizard"
				disabled={submitting}
				onclick={onClose}
			>
				×
			</button>
		</header>

		<div class="flex-1 overflow-y-auto px-6 py-5">
			{#if error}
				<div class="mb-4 rounded-md border border-danger/30 bg-danger/5 p-3 text-sm text-danger" role="alert">{error}</div>
			{/if}

			{#if step === 1}
				{#if blueprints.length === 0}
					<div class="rounded-lg border border-border bg-bg p-8 text-center text-sm text-text-muted">
						No starter site blueprints are currently available.
					</div>
				{:else}
					<div class="grid gap-4 md:grid-cols-2" role="group" aria-label="Starter site blueprints">
						{#each blueprints as bp (bp.slug)}
							<button
								type="button"
								aria-pressed={selectedSlug === bp.slug}
								class="flex flex-col gap-2 rounded-lg border p-4 text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent {selectedSlug === bp.slug ? 'border-accent bg-accent/5 ring-1 ring-accent' : 'border-border bg-surface hover:border-accent/50'}"
								onclick={() => chooseBlueprint(bp.slug)}
							>
								<div class="flex items-center justify-between gap-2">
									<span class="font-semibold text-text">{bp.name}</span>
									<span class="rounded bg-surface-hover px-2 py-0.5 text-[11px] font-medium uppercase tracking-wide text-text-muted">{bp.category}</span>
								</div>
								<p class="text-sm text-text-muted">{bp.tagline}</p>
								{#if bp.highlights.length > 0}
									<ul class="mt-1 space-y-1 text-xs text-text-muted">
										{#each bp.highlights.slice(0, 3) as item}
											<li>• {item}</li>
										{/each}
									</ul>
								{/if}
								<div class="mt-auto flex flex-wrap gap-1.5 pt-2">
									{#each bp.recommendedPlugins as plugin (plugin.slug)}
										<span class="rounded px-1.5 py-0.5 text-[11px] {plugin.installed ? 'bg-success/10 text-success' : 'bg-surface-hover text-text-muted'}">
											{plugin.slug}{plugin.installed ? '' : ' (not installed)'}
										</span>
									{/each}
								</div>
							</button>
						{/each}
					</div>
				{/if}
			{:else if step === 2 && selectedBlueprint}
				<form
					id="blueprint-site-form"
					class="space-y-5"
					onsubmit={(e) => {
						e.preventDefault();
						void provisionSite();
					}}
				>
					<div class="rounded-lg border border-border bg-bg p-4">
						<div class="flex flex-wrap items-center justify-between gap-2">
							<h3 class="font-semibold text-text">{selectedBlueprint.name}</h3>
							<span class="text-xs text-text-muted">{formatCounts(selectedBlueprint.recordCounts)}</span>
						</div>
						<p class="mt-1 text-sm text-text-muted">{selectedBlueprint.description}</p>
					</div>

					<div class="grid gap-4 md:grid-cols-2">
						<label class="block space-y-1 text-sm">
							<span class="font-medium text-text">Site Name</span>
							<input
								type="text"
								required
								class="admin-input admin-input-md w-full"
								placeholder="Acme Blog"
								maxlength="255"
								bind:value={siteName}
							/>
						</label>
						<label class="block space-y-1 text-sm">
							<span class="font-medium text-text">Domain</span>
							<input
								type="text"
								required
								class="admin-input admin-input-md w-full"
								placeholder="blog.example.com"
								aria-invalid={domain.trim() !== '' && !domainValid}
								aria-describedby="wizard-domain-help"
								bind:value={domain}
							/>
							<span id="wizard-domain-help" class="block text-xs {domain.trim() && !domainValid ? 'text-danger' : 'text-text-muted'}">
								{#if domain.trim() && !domainValid}
									Enter a hostname only (no https:// or port), e.g. blog.example.com or localhost.
								{:else}
									Hostname only, without protocol or port.
								{/if}
							</span>
						</label>
					</div>

					{#if selectedBlueprint.recommendedPlugins.length > 0}
						<div class="space-y-2">
							<h4 class="text-sm font-semibold text-text">Recommended Plugins</h4>
							<p class="text-xs text-text-muted">Installed plugins are pre-selected and can be opted out. Missing plugins will be skipped gracefully.</p>
							<div class="grid gap-2 sm:grid-cols-2">
								{#each selectedBlueprint.recommendedPlugins as plugin (plugin.slug)}
									<label class="flex items-center justify-between rounded-md border border-border px-3 py-2 text-sm {plugin.installed ? 'text-text' : 'opacity-60'}">
										<span class="flex items-center gap-2">
											<input
												type="checkbox"
												disabled={!plugin.installed}
												checked={plugin.installed && selectedPlugins.includes(plugin.slug)}
												onchange={(e) => togglePlugin(plugin.slug, e.currentTarget.checked)}
											/>
											<span>{plugin.name}</span>
										</span>
										<span class="text-[11px] {plugin.installed ? 'text-success' : 'text-text-muted'}">
											{plugin.installed ? 'Installed' : 'Not installed'}
										</span>
									</label>
								{/each}
							</div>
						</div>
					{/if}
				</form>
			{:else if step === 3 && result}
				<div class="space-y-5">
					<div class="rounded-lg border border-success/30 bg-success/5 p-4">
						<h3 class="font-semibold text-success">Site created successfully</h3>
						<p class="mt-1 text-sm text-text">
							<strong>{result.siteName}</strong> (<code class="text-xs">{result.domain}</code>, ID #{result.siteId}) is ready.
						</p>
					</div>

					<div class="grid gap-4 md:grid-cols-2">
						<div class="rounded-lg border border-border p-4">
							<h4 class="text-sm font-semibold text-text">Imported Content</h4>
							<ul class="mt-2 space-y-1 text-xs text-text-muted">
								{#each Object.entries(result.importedCounts) as [type, count] (type)}
									<li class="flex justify-between"><span>{type}</span><span class="font-medium text-text">{count}</span></li>
								{/each}
							</ul>
						</div>
						<div class="rounded-lg border border-border p-4">
							<h4 class="text-sm font-semibold text-text">Plugins</h4>
							{#if result.activatedPlugins.length > 0}
								<p class="mt-2 text-xs text-success">Activated: {result.activatedPlugins.join(', ')}</p>
							{/if}
							{#if result.skippedPlugins.length > 0}
								<ul class="mt-2 space-y-1 text-xs text-text-muted">
									{#each result.skippedPlugins as skipped (skipped.slug)}
										<li>Skipped {skipped.slug} ({skipped.reason})</li>
									{/each}
								</ul>
							{:else if result.activatedPlugins.length === 0}
								<p class="mt-2 text-xs text-text-muted">No plugins were activated.</p>
							{/if}
						</div>
					</div>

					{#if result.warnings.length > 0}
						<div class="rounded-md border border-warning/30 bg-warning/5 p-3 text-xs text-text-muted">
							<strong class="text-text">{result.warnings.length} import warning(s):</strong>
							<ul class="mt-1 space-y-0.5">
								{#each result.warnings.slice(0, 5) as warning}
									<li>• {warning.message}</li>
								{/each}
							</ul>
						</div>
					{/if}
				</div>
			{/if}
		</div>

		<footer class="flex items-center justify-between border-t border-border px-6 py-4">
			{#if step === 1}
				<button type="button" class="admin-btn admin-btn-ghost admin-btn-md" onclick={onClose}>Cancel</button>
				<button type="button" class="admin-btn admin-btn-primary admin-btn-md" disabled={!selectedBlueprint} onclick={() => (step = 2)}>Next: Configure Site</button>
			{:else if step === 2}
				<button type="button" class="admin-btn admin-btn-ghost admin-btn-md" disabled={submitting} onclick={goBack}>Back</button>
				<button
					type="submit"
					form="blueprint-site-form"
					class="admin-btn admin-btn-primary admin-btn-md"
					disabled={submitting || !siteName.trim() || !domainValid}
				>
					{submitting ? 'Creating site…' : 'Create Site'}
				</button>
			{:else if step === 3 && result}
				<button type="button" class="admin-btn admin-btn-ghost admin-btn-md" onclick={onClose}>Done</button>
				<div class="flex items-center gap-2">
					<button type="button" class="admin-btn admin-btn-secondary admin-btn-md" onclick={launchAdminTour}>Start Guided Tour</button>
					{#if safeEditorUrl}
						<a class="admin-btn admin-btn-primary admin-btn-md" href={safeEditorUrl} target="_blank" rel="noopener noreferrer">Open in Front-End Editor</a>
					{/if}
				</div>
			{/if}
		</footer>
	</div>
</div>
