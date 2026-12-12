/**
 * WCAG 2.2 AA color contrast checker against live computed styles & active
 * theme CSS custom properties (alpha-compositing translucent ancestor layers).
 */

/**
 * Parse a CSS `rgb(...)` / `rgba(...)` string into `{ r, g, b, a }` (0..255, 0..1).
 *
 * @param {string} cssColor
 * @returns {{ r: number, g: number, b: number, a: number } | null}
 */
export function parseCssColor(cssColor) {
	if (typeof cssColor !== 'string') return null;
	const trimmed = cssColor.trim().toLowerCase();
	if (!trimmed || trimmed === 'transparent') {
		return { r: 0, g: 0, b: 0, a: 0 };
	}
	const match = trimmed.match(/^rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:\s*[,/]\s*([\d.]+%?))?\s*\)$/);
	if (!match) return null;
	const r = Math.max(0, Math.min(255, Number(match[1])));
	const g = Math.max(0, Math.min(255, Number(match[2])));
	const b = Math.max(0, Math.min(255, Number(match[3])));
	let a = 1;
	if (match[4] !== undefined) {
		a = match[4].endsWith('%') ? Number(match[4].slice(0, -1)) / 100 : Number(match[4]);
		a = Math.max(0, Math.min(1, a));
	}
	return { r, g, b, a };
}

/**
 * Alpha-composite foreground color over an opaque/translucent background color.
 *
 * @param {{ r: number, g: number, b: number, a: number }} fg
 * @param {{ r: number, g: number, b: number, a: number }} bg
 * @returns {{ r: number, g: number, b: number, a: number }}
 */
export function compositeOver(fg, bg) {
	const a = fg.a + bg.a * (1 - fg.a);
	if (a <= 0) return { r: 255, g: 255, b: 255, a: 1 };
	return {
		r: (fg.r * fg.a + bg.r * bg.a * (1 - fg.a)) / a,
		g: (fg.g * fg.a + bg.g * bg.a * (1 - fg.a)) / a,
		b: (fg.b * fg.a + bg.b * bg.a * (1 - fg.a)) / a,
		a,
	};
}

/**
 * Compute WCAG 2.2 relative luminance for an sRGB color.
 *
 * @param {{ r: number, g: number, b: number }} color
 * @returns {number}
 */
export function relativeLuminance(color) {
	const toLinear = (channel) => {
		const c = channel / 255;
		return c <= 0.04045 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
	};
	return 0.2126 * toLinear(color.r) + 0.7152 * toLinear(color.g) + 0.0722 * toLinear(color.b);
}

/**
 * Compute WCAG 2.2 contrast ratio (>= 1.0).
 *
 * @param {{ r: number, g: number, b: number }} fg
 * @param {{ r: number, g: number, b: number }} bg
 * @returns {number}
 */
export function contrastRatio(fg, bg) {
	const l1 = relativeLuminance(fg);
	const l2 = relativeLuminance(bg);
	const lighter = Math.max(l1, l2);
	const darker = Math.min(l1, l2);
	return (lighter + 0.05) / (darker + 0.05);
}

/**
 * Resolve effective opaque background color for a DOM element by walking
 * ancestors up to `document.documentElement` (defaulting to white).
 *
 * @param {Element} el
 * @returns {{ r: number, g: number, b: number, a: number } | null}
 */
export function resolveEffectiveBackground(el) {
	if (typeof window === 'undefined' || !window.getComputedStyle) return null;
	const layers = [];
	let cur = el;
	while (cur && cur.nodeType === 1) {
		const cs = window.getComputedStyle(cur);
		if (cs.backgroundImage && cs.backgroundImage !== 'none') {
			return null; // Skip gradient/image backgrounds to avoid false positives
		}
		const parsed = parseCssColor(cs.backgroundColor);
		if (parsed && parsed.a > 0) {
			layers.push(parsed);
			if (parsed.a >= 0.999) break;
		}
		cur = cur.parentElement;
	}
	let effective = { r: 255, g: 255, b: 255, a: 1 };
	for (let i = layers.length - 1; i >= 0; i--) {
		effective = compositeOver(layers[i], effective);
	}
	return effective;
}

/**
 * Check color contrast across rendered `[data-block-id]` elements in the canvas.
 *
 * @param {ParentNode} rootEl
 * @returns {Array<{ code: string, severity: 'error'|'warning', message: string, blockId: string|null, criterion: string }>}
 */
export function runColorContrastChecks(rootEl) {
	if (typeof window === 'undefined' || !window.getComputedStyle || !rootEl) return [];
	const findings = [];
	const seenBlocks = new Set();
	const blocks = rootEl.querySelectorAll('[data-block-id]');

	for (const blockEl of blocks) {
		const blockId = blockEl.getAttribute('data-block-id');
		if (!blockId || seenBlocks.has(blockId)) continue;
		const targets = blockEl.querySelectorAll('h1, h2, h3, h4, h5, h6, p, a, button, label, span, li');
		for (const el of targets) {
			if (typeof el.closest === 'function' && el.closest('[data-block-id]') !== blockEl) continue;
			if (!el.textContent || !el.textContent.trim()) continue;
			const cs = window.getComputedStyle(el);
			if (cs.display === 'none' || cs.visibility === 'hidden' || Number(cs.opacity) === 0) continue;

			const fg = parseCssColor(cs.color);
			const bg = resolveEffectiveBackground(el);
			if (!fg || !bg) continue;
			const effectiveFg = fg.a < 1 ? compositeOver(fg, bg) : fg;
			const ratio = contrastRatio(effectiveFg, bg);

			const fontSizePx = parseFloat(cs.fontSize) || 16;
			const rawWeight = String(cs.fontWeight ?? '').toLowerCase();
			const fontWeight = (rawWeight === 'bold' || rawWeight === 'bolder') ? 700 : (parseInt(rawWeight, 10) || 400);
			const isLarge = fontSizePx >= 24 || (fontSizePx >= 18.67 && fontWeight >= 700);
			const minRatio = isLarge ? 3.0 : 4.5;

			if (ratio < minRatio) {
				seenBlocks.add(blockId);
				findings.push({
					code: 'wcag_color_contrast',
					severity: 'error',
					message: `Low text contrast (${ratio.toFixed(2)}:1; WCAG AA requires ${minRatio.toFixed(1)}:1 for ${isLarge ? 'large' : 'normal'} text).`,
					blockId,
					criterion: '1.4.3',
				});
				break;
			}
		}
	}
	return findings;
}
