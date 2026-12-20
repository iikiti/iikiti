<script lang="ts">
	import { onMount } from 'svelte';

	interface FontFamilyOption {
		id: number;
		slug: string;
		familyName: string;
		category: string;
		cssStack: string;
		variants: Array<{ weight: string; style: string; isVariable: boolean }>;
	}

	interface Props {
		field: Record<string, unknown>;
		value: unknown;
		onChange: (value: unknown) => void;
	}

	let { field, value, onChange }: Props = $props();

	const controlId = $derived(String(field.controlId ?? field.key ?? 'fontFamily'));
	const current = $derived(typeof value === 'string' ? value : '');

	let families = $state<FontFamilyOption[]>([]);
	let stylesheetHref = $state<string | null>(null);

	function sanitizePreviewFont(raw: string): string | undefined {
		const trimmed = raw.trim();
		if (!trimmed || trimmed.length > 256 || /[;{}<>\\"\u0000-\u001f\u007f]/.test(trimmed)) return undefined;
		if (/<\/style|\b(?:url|expression|attr)\s*\(/i.test(trimmed)) return undefined;
		return trimmed;
	}

	function ensureEditorStylesheet(href: string | null) {
		if (!href || !href.startsWith('/build/fonts/') || typeof document === 'undefined') return;
		const id = 'iikiti-fonts-editor-sheet';
		let link = document.getElementById(id) as HTMLLinkElement | null;
		if (!link) {
			link = document.createElement('link');
			link.id = id;
			link.rel = 'stylesheet';
			document.head.appendChild(link);
		}
		if (link.getAttribute('href') !== href) {
			link.setAttribute('href', href);
		}
	}

	onMount(() => {
		const configFonts = (globalThis as any).window?.iikiti?.config?.fonts;
		if (configFonts && Array.isArray(configFonts.families)) {
			families = configFonts.families;
			stylesheetHref = typeof configFonts.stylesheetHref === 'string' ? configFonts.stylesheetHref : null;
			ensureEditorStylesheet(stylesheetHref);
		}
	});

	const DESIGN_TOKEN_OPTIONS = [
		{ value: 'var(--iikiti-dt-font-sans)', label: 'Design Token: Sans' },
		{ value: 'var(--iikiti-dt-font-serif)', label: 'Design Token: Serif' },
		{ value: 'var(--iikiti-dt-font-mono)', label: 'Design Token: Mono' },
	];

	const SYSTEM_OPTIONS = [
		{ value: 'system-ui, sans-serif', label: 'System Sans' },
		{ value: 'Georgia, serif', label: 'System Serif' },
		{ value: 'ui-monospace, Menlo, monospace', label: 'System Mono' },
	];

	const primaryFamily = $derived(
		current
			.split(',')[0]
			.trim()
			.replace(/^'|'$/g, '')
			.toLowerCase(),
	);

	const selectedManaged = $derived(
		primaryFamily ? (families.find((f) => f.familyName.toLowerCase() === primaryFamily) ?? null) : null,
	);

	const isKnownOption = $derived(
		current === '' ||
			families.some((f) => f.cssStack === current) ||
			DESIGN_TOKEN_OPTIONS.some((o) => o.value === current) ||
			SYSTEM_OPTIONS.some((o) => o.value === current),
	);

	const safeCurrent = $derived(sanitizePreviewFont(current));
</script>

<div class="iikiti-font-control">
	<select
		id={controlId}
		value={current}
		onchange={(e) => onChange((e.currentTarget as HTMLSelectElement).value)}
		style:font-family={safeCurrent}
	>
		<option value="">Inherit</option>
		{#if !isKnownOption}
			<option value={current}>Custom: {current}</option>
		{/if}
		{#if families.length > 0}
			<optgroup label="Self-Hosted Web Fonts">
				{#each families as fam (fam.id)}
					<option value={fam.cssStack}>
						{fam.familyName} ({fam.category})
					</option>
				{/each}
			</optgroup>
		{/if}
		<optgroup label="Design Token Stacks">
			{#each DESIGN_TOKEN_OPTIONS as opt}
				<option value={opt.value}>{opt.label}</option>
			{/each}
		</optgroup>
		<optgroup label="System Stacks">
			{#each SYSTEM_OPTIONS as opt}
				<option value={opt.value}>{opt.label}</option>
			{/each}
		</optgroup>
	</select>
	{#if selectedManaged}
		<div class="iikiti-font-control__meta" style:font-family={sanitizePreviewFont(selectedManaged.cssStack)}>
			<span aria-hidden="true">Aa Bb Cc 0123</span>
			<span class="iikiti-font-control__weights">
				Available: {selectedManaged.variants.map((v) => `${v.weight}${v.style === 'italic' ? ' italic' : v.style === 'oblique' ? ' oblique' : ''}`).join(', ')}
			</span>
		</div>
	{/if}
</div>

<style>
	.iikiti-font-control { display: flex; flex-direction: column; gap: 0.35rem; }
	.iikiti-font-control select { width: 100%; }
	.iikiti-font-control__meta { display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; font-size: 0.78rem; padding: 0.25rem 0.45rem; border-radius: 0.35rem; background: var(--ik-surface-elevated, #f3f4f6); }
	.iikiti-font-control__weights { opacity: 0.8; font-size: 0.72rem; }
</style>
