import type { BlockElementAttrs, BlockStyleMap } from '../types.ts';

const SAFE_WEB_SCHEMES = new Set(['http:', 'https:', 'mailto:', 'tel:']);
const SAFE_MEDIA_SCHEMES = new Set(['http:', 'https:']);
const CONTROL_OR_BACKSLASH = /[\x00-\x1f\x7f\\]/;
const UNSAFE_CSS_VALUE = /(?:[;{}\\"']|url\s*\(|expression\s*\()/i;
const SAFE_COLOR = /^#[0-9a-fA-F]{3,8}$/;

const CSS_PROPERTY_MAP: Record<string, string> = {
	display: 'display',
	layout: 'display',
	flexDirection: 'flex-direction',
	justifyContent: 'justify-content',
	alignItems: 'align-items',
	align: 'text-align',
	width: 'width',
	height: 'height',
	minWidth: 'min-width',
	maxWidth: 'max-width',
	minHeight: 'min-height',
	maxHeight: 'max-height',
	aspectRatio: 'aspect-ratio',
	margin: 'margin',
	padding: 'padding',
	gap: 'gap',
	rowGap: 'row-gap',
	columnGap: 'column-gap',
	color: 'color',
	fontSize: 'font-size',
	fontWeight: 'font-weight',
	lineHeight: 'line-height',
	textAlign: 'text-align',
	backgroundColor: 'background-color',
	borderRadius: 'border-radius',
	borderWidth: 'border-width',
	borderColor: 'border-color',
	opacity: 'opacity',
};

const REACT_PROPERTY_MAP: Record<string, string> = {
	display: 'display',
	layout: 'display',
	flexDirection: 'flexDirection',
	justifyContent: 'justifyContent',
	alignItems: 'alignItems',
	align: 'textAlign',
	width: 'width',
	height: 'height',
	minWidth: 'minWidth',
	maxWidth: 'maxWidth',
	minHeight: 'minHeight',
	maxHeight: 'maxHeight',
	aspectRatio: 'aspectRatio',
	margin: 'margin',
	padding: 'padding',
	gap: 'gap',
	rowGap: 'rowGap',
	columnGap: 'columnGap',
	color: 'color',
	fontSize: 'fontSize',
	fontWeight: 'fontWeight',
	lineHeight: 'lineHeight',
	textAlign: 'textAlign',
	backgroundColor: 'backgroundColor',
	borderRadius: 'borderRadius',
	borderWidth: 'borderWidth',
	borderColor: 'borderColor',
	opacity: 'opacity',
};

/**
 * Validates URLs for rendered links. Allows relative paths (`/foo`, not `//` or
 * backslashes/control chars), hash fragments (`#id`), and `http:`, `https:`,
 * `mailto:`, `tel:`. Rejects `javascript:`, `vbscript:`, `data:`.
 */
export function sanitizeUrl(raw: string | undefined | null): string {
	return sanitizeWithSchemes(raw, SAFE_WEB_SCHEMES, true);
}

/**
 * Validates URLs for media `src` attributes (`<img>`, `<video>`, etc.).
 * Allows only root-relative paths and `http:` / `https:`.
 */
export function sanitizeMediaUrl(raw: string | undefined | null): string {
	return sanitizeWithSchemes(raw, SAFE_MEDIA_SCHEMES, false);
}

function sanitizeWithSchemes(raw: string | undefined | null, schemes: Set<string>, allowHash: boolean): string {
	if (!raw || typeof raw !== 'string') return '';
	const trimmed = raw.trim();
	if (trimmed === '' || CONTROL_OR_BACKSLASH.test(trimmed)) return '';
	if (trimmed.startsWith('/') && !trimmed.startsWith('//')) return trimmed;
	if (allowHash && trimmed.startsWith('#')) return trimmed;
	try {
		const parsed = new URL(trimmed);
		return schemes.has(parsed.protocol.toLowerCase()) ? trimmed : '';
	} catch {
		return '';
	}
}

export function sanitizeHexColor(raw: string | undefined | null): string {
	if (!raw || typeof raw !== 'string') return '';
	const trimmed = raw.trim();
	return SAFE_COLOR.test(trimmed) ? trimmed : '';
}

/**
 * Converts a normalized block `style.base` map into a safe inline CSS string.
 */
export function blockStyleToCss(style?: BlockStyleMap | null): string {
	const base = style?.base;
	if (!base || typeof base !== 'object') return '';

	const declarations: string[] = [];
	for (const [key, rawValue] of Object.entries(base)) {
		const cssProp = CSS_PROPERTY_MAP[key];
		if (!cssProp || rawValue === undefined || rawValue === null) continue;
		const value = String(rawValue).trim();
		if (value === '' || UNSAFE_CSS_VALUE.test(value)) continue;
		if (cssProp === 'aspect-ratio' && /^\d+:\d+$/.test(value)) {
			declarations.push(`${cssProp}: ${value.replace(':', ' / ')}`);
		} else {
			declarations.push(`${cssProp}: ${value}`);
		}
	}

	return declarations.join('; ');
}

/**
 * Converts a normalized block `style.base` map into an allowlisted React style object.
 */
export function blockStyleToObject(style?: BlockStyleMap | null): Record<string, string | number> {
	const base = style?.base;
	if (!base || typeof base !== 'object') return {};

	const out: Record<string, string | number> = {};
	for (const [key, rawValue] of Object.entries(base)) {
		const reactProp = REACT_PROPERTY_MAP[key];
		if (!reactProp || (typeof rawValue !== 'string' && typeof rawValue !== 'number')) continue;
		const valueStr = String(rawValue).trim();
		if (valueStr === '' || UNSAFE_CSS_VALUE.test(valueStr)) continue;
		out[reactProp] = reactProp === 'aspectRatio' && /^\d+:\d+$/.test(valueStr)
			? valueStr.replace(':', ' / ')
			: rawValue;
	}

	return out;
}

export function blockElementAttrs(element?: BlockElementAttrs | null): { id?: string; class?: string } {
	if (!element || typeof element !== 'object') return {};
	const attrs: { id?: string; class?: string } = {};
	if (typeof element.id === 'string' && element.id.trim() !== '') {
		attrs.id = element.id.trim();
	}
	if (typeof element.cssClass === 'string' && element.cssClass.trim() !== '') {
		attrs.class = element.cssClass.trim();
	}
	return attrs;
}
