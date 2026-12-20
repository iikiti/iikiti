<script lang="ts">
	import { onMount } from 'svelte';
	import { evaluateSemanticContrast, resolveColorRef, type ContrastPairResult } from './contrast';

	type TabKey = 'semantic' | 'palettes' | 'typography' | 'spacing' | 'presets';

	let tab = $state<TabKey>('semantic');
	let loading = $state(true);
	let saving = $state(false);
	let error = $state('');
	let contrastErrors = $state<ContrastPairResult[]>([]);
	let notice = $state('');
	let previewDark = $state(false);

	let site = $state<{ id: number; domain: string }>({ id: 0, domain: '' });
	let isAdmin = $state(false);
	let siteGroups = $state<any[]>([]);
	let presets = $state<any[]>([]);
	let fontStackPresets = $state<Record<string, string>>({});
	let fontAssets = $state<Array<{ id: number; title: string; publicToken: string }>>([]);
	let managedFonts = $state<Array<{ id: number; slug: string; familyName: string; category: string; fallbackStack: string[]; cssStack: string }>>([]);
	let stylesheetHref = $state<string | null>(null);
	let defaults = $state<any>({});
	let resolvedBaseline = $state<any>({});
	let provenance = $state<Record<string, string>>({});

	let activeScopeType = $state<'site' | 'site_group'>('site');
	let activeScopeId = $state<number>(0);
	let canEditScope = $state(true);

	let setName = $state('');
	let priority = $state(100);
	let active = $state(true);
	let enforceWcagAa = $state(false);
	let tokens = $state<any>({
		palettes: {},
		semantic: { light: {}, dark: {} },
		typography: {},
		spacing: {},
		radii: {},
	});
	let fontFaces = $state<Array<{ family: string; assetId: number; publicToken: string; weight: string; style: string; display: string }>>([]);

	let dtcgText = $state('');
	let showImportModal = $state(false);
	let loadController: AbortController | null = null;

	const SEMANTIC_KEYS = [
		'bg', 'surface', 'surface_elevated', 'text', 'muted', 'border',
		'accent', 'accent_hover', 'on_accent', 'focus',
		'danger', 'success', 'warning', 'info',
	];
	const PALETTE_GROUPS = ['primary', 'secondary', 'neutral'];
	const SWATCH_STEPS = ['50', '100', '200', '300', '400', '500', '600', '700', '800', '900', '950'];
	const SPACING_KEYS = ['space_1', 'space_2', 'space_3', 'space_4', 'space_5', 'space_6'];
	const RADII_KEYS = ['radius_sm', 'radius_md', 'radius_lg', 'radius_pill'];

	function clone<T>(v: T): T {
		return JSON.parse(JSON.stringify(v));
	}

	function safeCssLen(val: unknown, fallback: string): string {
		const s = typeof val === 'string' ? val.trim() : '';
		return /^(?:0|(?:[0-9]+(?:\.[0-9]{1,4})?)rem|(?:[0-9]{1,4})px)$/.test(s) ? s : fallback;
	}

	let effectivePalettes = $derived.by(() => {
		const base = clone(resolvedBaseline?.palettes ?? defaults?.palettes ?? {});
		for (const [g, swatches] of Object.entries(tokens?.palettes ?? {})) {
			if (swatches && typeof swatches === 'object') {
				base[g] = { ...(base[g] ?? {}), ...(swatches as Record<string, string>) };
			}
		}
		return base as Record<string, Record<string, string>>;
	});

	let effectiveLight = $derived.by(() => {
		const merged = {
			...(defaults?.semantic?.light ?? {}),
			...(activeScopeType === 'site' ? (resolvedBaseline?.semantic?.light ?? {}) : {}),
			...(tokens?.semantic?.light ?? {}),
		};
		const out: Record<string, string> = {};
		for (const [k, v] of Object.entries(merged)) {
			out[k] = typeof v === 'string' ? resolveColorRef(v, effectivePalettes, '#000000') : '#000000';
		}
		return out;
	});

	let effectiveDark = $derived.by(() => {
		const merged = {
			...(defaults?.semantic?.dark ?? {}),
			...(activeScopeType === 'site' ? (resolvedBaseline?.semantic?.dark ?? {}) : {}),
			...(tokens?.semantic?.dark ?? {}),
		};
		const out: Record<string, string> = {};
		for (const [k, v] of Object.entries(merged)) {
			out[k] = typeof v === 'string' ? resolveColorRef(v, effectivePalettes, '#ffffff') : '#ffffff';
		}
		return out;
	});

	let liveContrast = $derived(evaluateSemanticContrast(effectiveLight, effectiveDark, effectivePalettes));

	let previewTokens = $derived.by(() => {
		const sem = previewDark ? effectiveDark : effectiveLight;
		const typo = { ...(defaults?.typography ?? {}), ...(tokens?.typography ?? {}) };
		const sp = { ...(defaults?.spacing ?? {}), ...(tokens?.spacing ?? {}) };
		const rad = { ...(defaults?.radii ?? {}), ...(tokens?.radii ?? {}) };
		const fontSans = Array.isArray(typo.font_sans) && typo.font_sans.length > 0
			? typo.font_sans
					.map((f: unknown) => String(f ?? '').trim())
					.filter(Boolean)
					.map((f: string) => (f.includes(' ') ? `'${f.replace(/['"]/g, '')}'` : f))
					.join(', ')
			: typeof typo.font_sans === 'string' && fontStackPresets[typo.font_sans]
				? fontStackPresets[typo.font_sans]
				: 'system-ui, sans-serif';
		return {
			bg: sem.bg ?? '#ffffff',
			surface: sem.surface ?? '#f8f9fa',
			text: sem.text ?? '#111827',
			muted: sem.muted ?? '#4b5563',
			border: sem.border ?? '#9ca3af',
			accent: sem.accent ?? '#165b4a',
			accentHover: sem.accent_hover ?? '#104638',
			onAccent: sem.on_accent ?? '#ffffff',
			focus: sem.focus ?? '#0759a5',
			danger: sem.danger ?? '#a42323',
			success: sem.success ?? '#17653d',
			warning: sem.warning ?? '#754400',
			info: sem.info ?? '#0759a5',
			fontSans,
			radius: safeCssLen(rad.radius_md, '0.5rem'),
			space2: safeCssLen(sp.space_2, '1rem'),
		};
	});

	function pairBadgeFor(mode: 'light' | 'dark', key: string): ContrastPairResult | undefined {
		return liveContrast.pairs.find((p) => p.mode === mode && p.foregroundKey === key);
	}

	async function loadStudio() {
		loadController?.abort();
		loadController = new AbortController();
		loading = true;
		error = '';
		contrastErrors = [];
		try {
			const res = await fetch('/api/admin/design-tokens', {
				credentials: 'same-origin',
				signal: loadController.signal,
			});
			if (!res.ok) throw new Error(`HTTP ${res.status}`);
			const data = await res.json();
			site = data.site ?? { id: 0, domain: '' };
			isAdmin = Boolean(data.isAdmin);
			defaults = data.defaults ?? {};
			resolvedBaseline = data.resolved?.tokens ?? {};
			fontStackPresets = data.fontStackPresets ?? {};
			presets = Array.isArray(data.presets) ? data.presets : [];
			siteGroups = Array.isArray(data.siteGroups) ? data.siteGroups : [];
			fontAssets = Array.isArray(data.fontAssets) ? data.fontAssets : [];
			managedFonts = Array.isArray(data.managedFonts) ? data.managedFonts : [];
			stylesheetHref = data.stylesheetHref ?? null;
			provenance = data.resolved?.provenance ?? {};

			if (activeScopeId === 0) {
				activeScopeType = 'site';
				activeScopeId = site.id;
			}
			hydrateEditorForScope(data);
		} catch (e: any) {
			if (e?.name === 'AbortError') return;
			error = e?.message ?? 'Failed to load Design Token Studio.';
		} finally {
			loading = false;
		}
	}

	function hydrateEditorForScope(data?: any) {
		let currentSet: any = null;
		if (activeScopeType === 'site') {
			currentSet = data?.siteTokenSet ?? null;
			canEditScope = true;
		} else {
			const group = siteGroups.find((g) => g.id === activeScopeId);
			currentSet = group?.tokenSet ?? null;
			canEditScope = Boolean(group?.canEdit);
		}

		setName = currentSet?.name ?? (activeScopeType === 'site' ? `${site.domain || 'Site'} Tokens` : `Group #${activeScopeId} Tokens`);
		priority = currentSet?.priority ?? 100;
		active = currentSet?.active ?? true;
		enforceWcagAa = Boolean(currentSet?.enforceWcagAa ?? false);
		tokens = clone({
			palettes: currentSet?.tokens?.palettes ?? {},
			semantic: {
				light: currentSet?.tokens?.semantic?.light ?? {},
				dark: currentSet?.tokens?.semantic?.dark ?? {},
			},
			typography: currentSet?.tokens?.typography ?? {},
			spacing: currentSet?.tokens?.spacing ?? {},
			radii: currentSet?.tokens?.radii ?? {},
		});
		fontFaces = clone(Array.isArray(currentSet?.fontFaces) ? currentSet.fontFaces : []);
	}

	function selectScope(type: 'site' | 'site_group', id: number) {
		activeScopeType = type;
		activeScopeId = id;
		void loadStudio();
	}

	function resetSemanticKey(key: string) {
		const nextLight = { ...(tokens.semantic.light ?? {}) };
		const nextDark = { ...(tokens.semantic.dark ?? {}) };
		delete nextLight[key];
		delete nextDark[key];
		tokens.semantic = { light: nextLight, dark: nextDark };
	}

	async function saveTokens() {
		if (!canEditScope) return;
		saving = true;
		error = '';
		contrastErrors = [];
		notice = '';
		try {
			const res = await fetch(`/api/admin/design-tokens/scope/${activeScopeType}/${activeScopeId}`, {
				method: 'PUT',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					name: setName,
					priority,
					active,
					enforceWcagAa,
					tokens,
					fontFaces,
				}),
			});
			const body = await res.json().catch(() => null);
			if (!res.ok) {
				if (Array.isArray(body?.contrastFailures)) {
					contrastErrors = body.contrastFailures;
				}
				throw new Error(body?.error ?? `Save failed (HTTP ${res.status})`);
			}
			notice = `Saved and compiled CSS for ${body?.compiledSites?.length ?? 0} site(s).`;
			await loadStudio();
		} catch (e: any) {
			error = e?.message ?? 'Failed to save design tokens.';
		} finally {
			saving = false;
		}
	}

	async function resetScope() {
		if (!canEditScope) return;
		saving = true;
		error = '';
		notice = '';
		try {
			const res = await fetch(`/api/admin/design-tokens/scope/${activeScopeType}/${activeScopeId}`, {
				method: 'DELETE',
				credentials: 'same-origin',
			});
			const body = await res.json().catch(() => null);
			if (!res.ok) {
				throw new Error(body?.error ?? `Reset failed (HTTP ${res.status})`);
			}
			notice = 'Scope overrides reset to inherited defaults.';
			await loadStudio();
		} catch (e: any) {
			error = e?.message ?? 'Failed to reset scope.';
		} finally {
			saving = false;
		}
	}

	function applyPreset(preset: any) {
		tokens = clone({
			palettes: preset.tokens?.palettes ?? tokens.palettes ?? {},
			semantic: {
				light: preset.tokens?.semantic?.light ?? {},
				dark: preset.tokens?.semantic?.dark ?? {},
			},
			typography: preset.tokens?.typography ?? {},
			spacing: preset.tokens?.spacing ?? {},
			radii: preset.tokens?.radii ?? {},
		});
		notice = `Applied preset "${preset.name}" to draft. Click Save & Compile to publish.`;
	}

	async function exportDtcg() {
		if (!canEditScope) return;
		error = '';
		try {
			const res = await fetch(`/api/admin/design-tokens/export/${activeScopeType}/${activeScopeId}`, {
				credentials: 'same-origin',
			});
			if (!res.ok) throw new Error(`Export failed (HTTP ${res.status})`);
			const json = await res.json();
			dtcgText = JSON.stringify(json, null, 2);
			showImportModal = true;
		} catch (e: any) {
			error = e?.message ?? 'Export failed.';
		}
	}

	async function importDtcg() {
		error = '';
		try {
			const parsed = JSON.parse(dtcgText);
			const res = await fetch('/api/admin/design-tokens/import', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					scopeType: activeScopeType,
					scopeId: activeScopeId,
					dtcg: parsed,
				}),
			});
			const body = await res.json().catch(() => null);
			if (!res.ok) throw new Error(body?.error ?? `Import failed (HTTP ${res.status})`);
			tokens = {
				palettes: body?.tokens?.palettes ?? {},
				semantic: {
					light: body?.tokens?.semantic?.light ?? {},
					dark: body?.tokens?.semantic?.dark ?? {},
				},
				typography: body?.tokens?.typography ?? {},
				spacing: body?.tokens?.spacing ?? {},
				radii: body?.tokens?.radii ?? {},
			};
			showImportModal = false;
			notice = 'Imported W3C DTCG tokens into draft. Click Save & Compile to publish.';
		} catch (e: any) {
			error = e?.message ?? 'Invalid DTCG JSON.';
		}
	}

	function addFontFace() {
		const first = fontAssets[0];
		if (!first) return;
		fontFaces = [
			...fontFaces,
			{
				family: 'BrandSans',
				assetId: first.id,
				publicToken: first.publicToken,
				weight: '400',
				style: 'normal',
				display: 'swap',
			},
		];
	}

	function removeFontFace(idx: number) {
		fontFaces = fontFaces.filter((_, i) => i !== idx);
	}

	onMount(() => {
		void loadStudio();
	});
</script>

<svelte:window onkeydown={(e) => { if (e.key === 'Escape' && showImportModal) showImportModal = false; }} />

<section class="iikiti-dt-studio">
	<header class="iikiti-dt-header">
		<div>
			<h1>Design Token Studio</h1>
			<p class="iikiti-dt-subtitle">
				Multi-brand palettes, light/dark semantic pairs with live WCAG 2.1 contrast checks, and content-hashed CSS delivery.
			</p>
		</div>
		<div class="iikiti-dt-actions">
			{#if canEditScope}
				<button type="button" onclick={exportDtcg}>DTCG Import / Export</button>
				<button type="button" onclick={resetScope} disabled={saving}>Reset Scope</button>
				<button type="button" class="primary" onclick={saveTokens} disabled={saving}>
					{saving ? 'Saving…' : 'Save & Compile'}
				</button>
			{/if}
		</div>
	</header>

	{#if error}
		<div class="iikiti-dt-alert iikiti-dt-alert--error" role="alert">
			{error}
			{#if contrastErrors.length > 0}
				<ul>
					{#each contrastErrors as f}
						<li>{f.mode} {f.foregroundKey}/{f.backgroundKey}: {f.ratio}:1 (needs {f.thresholdAa}:1)</li>
					{/each}
				</ul>
			{/if}
		</div>
	{/if}
	{#if notice}
		<div class="iikiti-dt-alert iikiti-dt-alert--ok" role="status">{notice}</div>
	{/if}

	{#if !liveContrast.passingAa}
		<div class="iikiti-dt-alert iikiti-dt-alert--warn" role="status">
			<strong>WCAG AA Contrast Warning:</strong>
			{liveContrast.failures.length} pair(s) below AA threshold
			({liveContrast.failures.slice(0, 3).map((f: ContrastPairResult) => `${f.mode} ${f.foregroundKey}/${f.backgroundKey} (${f.ratio}:1)`).join(', ')}).
		</div>
	{/if}

	<div class="iikiti-dt-scope-bar">
		<label>
			Scope:
			<select
				value={`${activeScopeType}:${activeScopeId}`}
				onchange={(e) => {
					const [t, id] = (e.currentTarget as HTMLSelectElement).value.split(':');
					selectScope(t as 'site' | 'site_group', Number(id));
				}}
			>
				<option value={`site:${site.id}`}>Site: {site.domain || `#${site.id}`}</option>
				{#each siteGroups as g}
					<option value={`site_group:${g.id}`}>
						SiteGroup: {g.label} {g.canEdit ? '' : '(Read-only)'}
					</option>
				{/each}
			</select>
		</label>

		<label>
			Name:
			<input type="text" bind:value={setName} disabled={!canEditScope} maxlength="120" />
		</label>

		{#if activeScopeType === 'site_group'}
			<label>
				Priority:
				<input type="number" bind:value={priority} min="0" max="10000" disabled={!canEditScope} />
			</label>
		{/if}

		<label>
			<input type="checkbox" bind:checked={active} disabled={!canEditScope} />
			Active
		</label>

		<label>
			<input type="checkbox" bind:checked={enforceWcagAa} disabled={!canEditScope} />
			Enforce WCAG AA on publish
		</label>

		{#if stylesheetHref}
			<code class="iikiti-dt-href">{stylesheetHref}</code>
		{/if}
	</div>

	<nav class="iikiti-dt-tabs" role="tablist">
		<button type="button" role="tab" id="tab-semantic" aria-controls="panel-semantic" aria-selected={tab === 'semantic'} onclick={() => (tab = 'semantic')}>Semantic Light / Dark</button>
		<button type="button" role="tab" id="tab-palettes" aria-controls="panel-palettes" aria-selected={tab === 'palettes'} onclick={() => (tab = 'palettes')}>Brand Palettes</button>
		<button type="button" role="tab" id="tab-typography" aria-controls="panel-typography" aria-selected={tab === 'typography'} onclick={() => (tab = 'typography')}>Typography &amp; Webfonts</button>
		<button type="button" role="tab" id="tab-spacing" aria-controls="panel-spacing" aria-selected={tab === 'spacing'} onclick={() => (tab = 'spacing')}>Spacing &amp; Radii</button>
		<button type="button" role="tab" id="tab-presets" aria-controls="panel-presets" aria-selected={tab === 'presets'} onclick={() => (tab = 'presets')}>Presets</button>
	</nav>

	{#if loading}
		<p>Loading design tokens…</p>
	{:else}
		<div class="iikiti-dt-layout">
			<div class="iikiti-dt-editor" role="tabpanel" id={`panel-${tab}`} aria-labelledby={`tab-${tab}`}>
				{#if tab === 'semantic'}
					<div class="iikiti-dt-grid">
						{#each SEMANTIC_KEYS as key}
							{@const lightBadge = pairBadgeFor('light', key)}
							{@const darkBadge = pairBadgeFor('dark', key)}
							<div class="iikiti-dt-row">
								<span class="iikiti-dt-key">{key}</span>
								<label>
									Light
									<input
										type="color"
										value={effectiveLight[key] ?? '#000000'}
										disabled={!canEditScope}
										oninput={(e) => {
											tokens.semantic.light = { ...tokens.semantic.light, [key]: (e.currentTarget as HTMLInputElement).value };
										}}
									/>
									{#if lightBadge}
										<span class="iikiti-dt-badge" class:pass={lightBadge.passesAa} class:fail={!lightBadge.passesAa}>
											{lightBadge.ratio}:1 {lightBadge.passesAaa ? 'AAA' : lightBadge.passesAa ? 'AA' : 'FAIL'}
										</span>
									{/if}
								</label>
								<label>
									Dark
									<input
										type="color"
										value={effectiveDark[key] ?? '#ffffff'}
										disabled={!canEditScope}
										oninput={(e) => {
											tokens.semantic.dark = { ...tokens.semantic.dark, [key]: (e.currentTarget as HTMLInputElement).value };
										}}
									/>
									{#if darkBadge}
										<span class="iikiti-dt-badge" class:pass={darkBadge.passesAa} class:fail={!darkBadge.passesAa}>
											{darkBadge.ratio}:1 {darkBadge.passesAaa ? 'AAA' : darkBadge.passesAa ? 'AA' : 'FAIL'}
										</span>
									{/if}
								</label>
								<span class="iikiti-dt-prov">
									{provenance[`semantic.light.${key}`] ?? 'default'}
									{#if canEditScope && (tokens.semantic.light?.[key] || tokens.semantic.dark?.[key])}
										<button type="button" class="iikiti-dt-reset-btn" onclick={() => resetSemanticKey(key)}>Reset</button>
									{/if}
								</span>
							</div>
						{/each}
					</div>
				{:else if tab === 'palettes'}
					<div class="iikiti-dt-section">
						{#each PALETTE_GROUPS as group}
							<h3>{group}</h3>
							<div class="iikiti-dt-swatches">
								{#each SWATCH_STEPS as step}
									<label class="iikiti-dt-swatch">
										<span>{step}</span>
										<input
											type="color"
											value={effectivePalettes[group]?.[step] ?? '#888888'}
											disabled={!canEditScope}
											oninput={(e) => {
												const nextGroup = { ...(tokens.palettes[group] ?? {}), [step]: (e.currentTarget as HTMLInputElement).value };
												tokens.palettes = { ...tokens.palettes, [group]: nextGroup };
											}}
										/>
									</label>
								{/each}
							</div>
						{/each}
					</div>
				{:else if tab === 'typography'}
					<div class="iikiti-dt-section">
						<div class="iikiti-dt-fields">
							{#each ['font_sans', 'font_serif', 'font_mono'] as fkey}
								<label>
									{fkey}
									<select
										value={Array.isArray(tokens.typography[fkey]) ? `managed:${tokens.typography[fkey][0] ?? ''}` : (typeof tokens.typography[fkey] === 'string' ? tokens.typography[fkey] : (defaults?.typography?.[fkey] ?? 'system-sans'))}
										disabled={!canEditScope}
										onchange={(e) => {
											const val = (e.currentTarget as HTMLSelectElement).value;
											if (val.startsWith('managed:')) {
												const famName = val.slice('managed:'.length);
												const found = managedFonts.find((f) => f.familyName === famName);
												const fallback = found?.fallbackStack?.length ? found.fallbackStack : [fkey === 'font_serif' ? 'serif' : fkey === 'font_mono' ? 'monospace' : 'sans-serif'];
												tokens.typography = { ...tokens.typography, [fkey]: [famName, ...fallback] };
											} else {
												tokens.typography = { ...tokens.typography, [fkey]: val };
											}
										}}
									>
										<optgroup label="System Font Stacks">
											{#each Object.keys(fontStackPresets) as presetKey}
												<option value={presetKey}>{presetKey}</option>
											{/each}
										</optgroup>
										{#if managedFonts.length > 0}
											<optgroup label="Self-Hosted Fonts (iikiti-fonts)">
												{#each managedFonts as font}
													<option value={`managed:${font.familyName}`}>{font.familyName} ({font.category})</option>
												{/each}
											</optgroup>
										{/if}
										{#if Array.isArray(tokens.typography[fkey]) && tokens.typography[fkey][0] && !managedFonts.some((f) => f.familyName === tokens.typography[fkey][0])}
											<option value={`managed:${tokens.typography[fkey][0]}`}>{tokens.typography[fkey][0]} (unavailable)</option>
										{/if}
									</select>
								</label>
							{/each}
							<label>
								Base Size (rem)
								<input type="number" step="0.0625" min="0.75" max="1.5" value={tokens.typography.base_size_rem ?? defaults?.typography?.base_size_rem ?? 1} disabled={!canEditScope} oninput={(e) => (tokens.typography = { ...tokens.typography, base_size_rem: Number((e.currentTarget as HTMLInputElement).value) })} />
							</label>
							<label>
								Scale Ratio
								<input type="number" step="0.025" min="1.125" max="1.5" value={tokens.typography.scale_ratio ?? defaults?.typography?.scale_ratio ?? 1.25} disabled={!canEditScope} oninput={(e) => (tokens.typography = { ...tokens.typography, scale_ratio: Number((e.currentTarget as HTMLInputElement).value) })} />
							</label>
							<label>
								Body Line Height
								<input type="number" step="0.05" min="1.2" max="2.0" value={tokens.typography.line_height_body ?? defaults?.typography?.line_height_body ?? 1.6} disabled={!canEditScope} oninput={(e) => (tokens.typography = { ...tokens.typography, line_height_body: Number((e.currentTarget as HTMLInputElement).value) })} />
							</label>
							<label>
								Heading Line Height
								<input type="number" step="0.05" min="1.0" max="1.5" value={tokens.typography.line_height_heading ?? defaults?.typography?.line_height_heading ?? 1.15} disabled={!canEditScope} oninput={(e) => (tokens.typography = { ...tokens.typography, line_height_heading: Number((e.currentTarget as HTMLInputElement).value) })} />
							</label>
							<label>
								Reading Width (ch)
								<input type="number" min="45" max="100" value={tokens.typography.reading_width_ch ?? defaults?.typography?.reading_width_ch ?? 74} disabled={!canEditScope} oninput={(e) => (tokens.typography = { ...tokens.typography, reading_width_ch: Number((e.currentTarget as HTMLInputElement).value) })} />
							</label>
							<label>
								Content Width (rem)
								<input type="number" min="40" max="120" value={tokens.typography.content_width_rem ?? defaults?.typography?.content_width_rem ?? 72} disabled={!canEditScope} oninput={(e) => (tokens.typography = { ...tokens.typography, content_width_rem: Number((e.currentTarget as HTMLInputElement).value) })} />
							</label>
						</div>

						<h3>Self-Hosted Fonts &amp; Legacy DAM WOFF2 @font-face</h3>
						<p class="iikiti-dt-subtitle">Manage self-hosted WOFF2/TTF/OTF/ZIP fonts with automatic variant detection and subsetting in <a href="/admin#/fonts">Web Fonts</a>. Legacy DAM WOFF2 entries below remain supported when not managed by <code>iikiti-fonts</code>.</p>
						{#if fontAssets.length === 0}
							<p class="iikiti-dt-subtitle">Upload a public <code>.woff2</code> font asset in the Digital Asset Manager to enable self-hosted @font-face rules.</p>
						{:else if canEditScope}
							<button type="button" onclick={addFontFace}>+ Add WOFF2 Font</button>
						{/if}
						{#each fontFaces as face, idx}
							<div class="iikiti-dt-font-row">
								<input type="text" aria-label="Font family" bind:value={face.family} placeholder="Family" disabled={!canEditScope} />
								<select
									aria-label="WOFF2 DAM asset"
									value={face.assetId}
									disabled={!canEditScope}
									onchange={(e) => {
										const id = Number((e.currentTarget as HTMLSelectElement).value);
										const found = fontAssets.find((a) => a.id === id);
										face.assetId = id;
										face.publicToken = found?.publicToken ?? '';
									}}
								>
									<option value={0}>Select WOFF2 Asset…</option>
									{#each fontAssets as asset}
										<option value={asset.id}>{asset.title} (#{asset.id})</option>
									{/each}
								</select>
								<input type="text" aria-label="Font weight" bind:value={face.weight} placeholder="400 or 100 900" disabled={!canEditScope} />
								<select aria-label="Font style" bind:value={face.style} disabled={!canEditScope}>
									<option value="normal">normal</option>
									<option value="italic">italic</option>
									<option value="oblique">oblique</option>
								</select>
								<select aria-label="Font display" bind:value={face.display} disabled={!canEditScope}>
									<option value="swap">swap</option>
									<option value="optional">optional</option>
									<option value="fallback">fallback</option>
								</select>
								{#if canEditScope}
									<button type="button" onclick={() => removeFontFace(idx)}>Remove</button>
								{/if}
							</div>
						{/each}
					</div>
				{:else if tab === 'spacing'}
					<div class="iikiti-dt-section">
						<h3>Spacing</h3>
						<div class="iikiti-dt-fields">
							{#each SPACING_KEYS as skey}
								<label>
									{skey}
									<input type="text" value={tokens.spacing[skey] ?? defaults?.spacing?.[skey] ?? '1rem'} disabled={!canEditScope} oninput={(e) => (tokens.spacing = { ...tokens.spacing, [skey]: (e.currentTarget as HTMLInputElement).value })} />
								</label>
							{/each}
						</div>
						<h3>Radii</h3>
						<div class="iikiti-dt-fields">
							{#each RADII_KEYS as rkey}
								<label>
									{rkey}
									<input type="text" value={tokens.radii[rkey] ?? defaults?.radii?.[rkey] ?? '0.5rem'} disabled={!canEditScope} oninput={(e) => (tokens.radii = { ...tokens.radii, [rkey]: (e.currentTarget as HTMLInputElement).value })} />
								</label>
							{/each}
						</div>
					</div>
				{:else if tab === 'presets'}
					<div class="iikiti-dt-presets">
						{#each presets as preset}
							<div class="iikiti-dt-preset-card">
								<h4>{preset.name}</h4>
								<p>{preset.description}</p>
								{#if canEditScope}
									<button type="button" onclick={() => applyPreset(preset)}>Apply Preset</button>
								{/if}
							</div>
						{/each}
					</div>
				{/if}
			</div>

			<aside
				class="iikiti-dt-preview"
				style:--dt-bg={previewTokens.bg}
				style:--dt-surface={previewTokens.surface}
				style:--dt-text={previewTokens.text}
				style:--dt-muted={previewTokens.muted}
				style:--dt-border={previewTokens.border}
				style:--dt-accent={previewTokens.accent}
				style:--dt-on-accent={previewTokens.onAccent}
				style:--dt-focus={previewTokens.focus}
				style:--dt-danger={previewTokens.danger}
				style:--dt-success={previewTokens.success}
				style:--dt-warning={previewTokens.warning}
				style:--dt-info={previewTokens.info}
				style:--dt-font-sans={previewTokens.fontSans}
				style:--dt-radius={previewTokens.radius}
				style:--dt-space-2={previewTokens.space2}
			>
				<div class="iikiti-dt-preview-bar">
					<strong>Live Preview</strong>
					<button type="button" onclick={() => (previewDark = !previewDark)}>
						{previewDark ? 'Switch to Light' : 'Switch to Dark'}
					</button>
				</div>
				<div class="iikiti-dt-preview-canvas">
					<h2>Sample Brand Heading</h2>
					<p>Body text demonstrating contrast against the page background and <a href="#preview" onclick={(e) => e.preventDefault()}>accent link</a>.</p>
					<div class="iikiti-dt-preview-card">
						<p class="muted">Muted metadata on elevated surface</p>
						<button type="button" class="accent-btn">Primary Action</button>
					</div>
					<div class="iikiti-dt-status-strip">
						<span class="st-success">Success</span>
						<span class="st-warning">Warning</span>
						<span class="st-danger">Danger</span>
						<span class="st-info">Info</span>
					</div>
				</div>
			</aside>
		</div>
	{/if}

	{#if showImportModal}
		<div class="iikiti-dt-modal" role="dialog" aria-modal="true" aria-label="W3C DTCG JSON Import/Export">
			<h3>W3C DTCG JSON</h3>
			<label for="dtcg-json-input">Token JSON</label>
			<textarea id="dtcg-json-input" rows="12" bind:value={dtcgText}></textarea>
			<div class="iikiti-dt-actions">
				<button type="button" onclick={() => (showImportModal = false)}>Close</button>
				{#if canEditScope}
					<button type="button" class="primary" onclick={importDtcg}>Import JSON</button>
				{/if}
			</div>
		</div>
	{/if}
</section>

<style>
	.iikiti-dt-studio { display: flex; flex-direction: column; gap: 1rem; padding: 1rem; }
	.iikiti-dt-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap; }
	.iikiti-dt-actions { display: flex; gap: 0.5rem; }
	.iikiti-dt-scope-bar { display: flex; gap: 1rem; align-items: center; flex-wrap: wrap; }
	.iikiti-dt-tabs { display: flex; gap: 0.5rem; border-bottom: 1px solid var(--ik-panel-border, #ddd); padding-bottom: 0.5rem; flex-wrap: wrap; }
	.iikiti-dt-layout { display: grid; grid-template-columns: 1.4fr 1fr; gap: 1.5rem; }
	.iikiti-dt-row { display: grid; grid-template-columns: 9rem auto auto 1fr; gap: 0.75rem; align-items: center; padding: 0.35rem 0; }
	.iikiti-dt-fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr)); gap: 0.75rem; }
	.iikiti-dt-swatches { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 1rem; }
	.iikiti-dt-swatch { display: flex; flex-direction: column; align-items: center; font-size: 0.75rem; }
	.iikiti-dt-badge { font-size: 0.7rem; padding: 0.1rem 0.35rem; border-radius: 0.25rem; margin-left: 0.25rem; }
	.iikiti-dt-badge.pass { background: #dcfce7; color: #166534; }
	.iikiti-dt-badge.fail { background: #fee2e2; color: #991b1b; }
	.iikiti-dt-font-row { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-top: 0.5rem; }
	.iikiti-dt-preview { border: 1px solid var(--ik-panel-border, #ddd); border-radius: 0.5rem; overflow: hidden; }
	.iikiti-dt-preview-bar { display: flex; justify-content: space-between; padding: 0.5rem 0.75rem; border-bottom: 1px solid var(--ik-panel-border, #ddd); }
	.iikiti-dt-preview-canvas { background: var(--dt-bg); color: var(--dt-text); font-family: var(--dt-font-sans); padding: var(--dt-space-2); }
	.iikiti-dt-preview-canvas a { color: var(--dt-accent); }
	.iikiti-dt-preview-canvas :focus-visible { outline: 3px solid var(--dt-focus); outline-offset: 2px; }
	.iikiti-dt-preview-card { background: var(--dt-surface); border: 1px solid var(--dt-border); border-radius: var(--dt-radius); padding: 1rem; margin-top: 0.75rem; }
	.iikiti-dt-preview-card .muted { color: var(--dt-muted); }
	.iikiti-dt-preview-card .accent-btn { background: var(--dt-accent); color: var(--dt-on-accent); border: none; border-radius: var(--dt-radius); padding: 0.5rem 1rem; }
	.iikiti-dt-status-strip { display: flex; gap: 0.75rem; margin-top: 0.75rem; font-weight: 600; font-size: 0.85rem; }
	.iikiti-dt-status-strip .st-success { color: var(--dt-success); }
	.iikiti-dt-status-strip .st-warning { color: var(--dt-warning); }
	.iikiti-dt-status-strip .st-danger { color: var(--dt-danger); }
	.iikiti-dt-status-strip .st-info { color: var(--dt-info); }
	.iikiti-dt-alert { padding: 0.75rem 1rem; border-radius: 0.375rem; }
	.iikiti-dt-alert--error { background: #fee2e2; color: #991b1b; }
	.iikiti-dt-alert--warn { background: #fef3c7; color: #92400e; }
	.iikiti-dt-alert--ok { background: #dcfce7; color: #166534; }
	.iikiti-dt-modal { border: 1px solid var(--ik-panel-border, #ddd); padding: 1rem; border-radius: 0.5rem; display: flex; flex-direction: column; gap: 0.5rem; }
</style>
