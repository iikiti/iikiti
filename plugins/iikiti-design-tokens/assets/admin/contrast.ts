export interface ContrastPairResult {
	mode: 'light' | 'dark';
	foregroundKey: string;
	backgroundKey: string;
	foreground: string;
	background: string;
	ratio: number;
	thresholdAa: number;
	thresholdAaa: number;
	passesAa: boolean;
	passesAaa: boolean;
	category: 'text' | 'ui';
}

export const REQUIRED_CONTRAST_PAIRS: ReadonlyArray<readonly [string, string, 'text' | 'ui']> = [
	['text', 'bg', 'text'],
	['text', 'surface', 'text'],
	['muted', 'bg', 'text'],
	['muted', 'surface', 'text'],
	['accent', 'bg', 'text'],
	['accent', 'surface', 'text'],
	['on_accent', 'accent', 'text'],
	['on_accent', 'accent_hover', 'text'],
	['danger', 'bg', 'text'],
	['danger', 'surface', 'text'],
	['success', 'bg', 'text'],
	['success', 'surface', 'text'],
	['warning', 'bg', 'text'],
	['warning', 'surface', 'text'],
	['border', 'bg', 'ui'],
	['border', 'surface', 'ui'],
	['focus', 'bg', 'ui'],
	['focus', 'surface', 'ui'],
];

const PALETTE_REF_RE = /^\{palette\.([a-z][a-z0-9-]{0,31})\.(50|[1-9]00|950)\}$/;

function linearize(channel: number): number {
	return channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
}

export function resolveColorRef(
	value: string,
	palettes: Record<string, Record<string, string>> = {},
	fallback = '#000000',
): string {
	const trimmed = value.trim();
	const match = PALETTE_REF_RE.exec(trimmed);
	if (match) {
		const resolved = palettes[match[1]]?.[match[2]];
		if (typeof resolved === 'string' && /^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(resolved)) {
			return resolved;
		}
		return fallback;
	}
	return /^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(trimmed) ? trimmed : fallback;
}

export function relativeLuminance(hex: string): number {
	let clean = hex.trim().replace(/^#/, '');
	if (clean.length === 3) {
		clean = clean[0] + clean[0] + clean[1] + clean[1] + clean[2] + clean[2];
	}
	if (!/^[0-9a-fA-F]{6}$/.test(clean)) {
		return 0;
	}
	const r = parseInt(clean.slice(0, 2), 16) / 255;
	const g = parseInt(clean.slice(2, 4), 16) / 255;
	const b = parseInt(clean.slice(4, 6), 16) / 255;
	return 0.2126 * linearize(r) + 0.7152 * linearize(g) + 0.0722 * linearize(b);
}

/**
 * Unrounded WCAG 2.1 contrast ratio (used for AA/AAA threshold comparison to
 * match PHP WcagContrastChecker byte-for-byte).
 */
export function contrastRatioRaw(hexA: string, hexB: string): number {
	const lumA = relativeLuminance(hexA);
	const lumB = relativeLuminance(hexB);
	const lighter = Math.max(lumA, lumB);
	const darker = Math.min(lumA, lumB);
	return (lighter + 0.05) / (darker + 0.05);
}

export function contrastRatio(hexA: string, hexB: string): number {
	return Math.round(contrastRatioRaw(hexA, hexB) * 100) / 100;
}

export function evaluateSemanticContrast(
	light: Record<string, string>,
	dark: Record<string, string>,
	palettes: Record<string, Record<string, string>> = {},
): { passingAa: boolean; passingAaa: boolean; pairs: ContrastPairResult[]; failures: ContrastPairResult[] } {
	const pairs: ContrastPairResult[] = [];
	const failures: ContrastPairResult[] = [];
	let passingAa = true;
	let passingAaa = true;

	for (const [mode, palette] of [
		['light', light] as const,
		['dark', dark] as const,
	]) {
		for (const [fgKey, bgKey, category] of REQUIRED_CONTRAST_PAIRS) {
			const rawFg = palette[fgKey] ?? '';
			const rawBg = palette[bgKey] ?? '';
			if (!rawFg || !rawBg) continue;
			const fg = resolveColorRef(rawFg, palettes);
			const bg = resolveColorRef(rawBg, palettes);
			const rawRatio = contrastRatioRaw(fg, bg);
			const thresholdAa = category === 'ui' ? 3.0 : 4.5;
			const thresholdAaa = category === 'ui' ? 4.5 : 7.0;
			const passesAa = rawRatio >= thresholdAa;
			const passesAaa = rawRatio >= thresholdAaa;
			const result: ContrastPairResult = {
				mode,
				foregroundKey: fgKey,
				backgroundKey: bgKey,
				foreground: fg,
				background: bg,
				ratio: Math.round(rawRatio * 100) / 100,
				thresholdAa,
				thresholdAaa,
				passesAa,
				passesAaa,
				category,
			};
			pairs.push(result);
			if (!passesAa) {
				passingAa = false;
				failures.push(result);
			}
			if (!passesAaa) {
				passingAaa = false;
			}
		}
	}

	return { passingAa, passingAaa, pairs, failures };
}
