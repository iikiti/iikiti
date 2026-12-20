import type { DeliveryBlock } from '../types.ts';

/**
 * Matches `{{namespace.key}}` and `{{namespace.key|format}}` tokens using the
 * same strict grammar as the server-side `DynamicVariableResolver`.
 */
export const INLINE_TOKEN_PATTERN = /\{\{([a-z][a-z0-9_.-]{1,120})(?:\|([a-z][a-z0-9_-]{1,32}))?\}\}/g;

export interface ParsedInlineToken {
	raw: string;
	token: string;
	namespace: string;
	key: string;
	format: string | null;
}

export interface InlineTokenContext {
	user?: {
		display_name?: string;
		first_name?: string;
		username?: string;
		email?: string;
		locale?: string;
		timezone?: string;
	};
	site?: Record<string, string | number | boolean | null | undefined>;
	date?: Record<string, string | number | boolean | null | undefined>;
	entry?: Record<string, string | number | boolean | null | undefined>;
	custom?: Record<string, Record<string, string | number | boolean | null | undefined>>;
}

export interface ResolveInlineTokensOptions {
	/** HTML-escape resolved values by default to prevent XSS. */
	escapeHtml?: boolean;
	/** Preserve unrecognized tokens instead of replacing with `''`. */
	preserveUnknown?: boolean;
	/** Allowlisted `user.*` fields (defaults to the safe member display fields). */
	allowedUserFields?: ReadonlySet<string>;
}

const DEFAULT_ALLOWED_USER_FIELDS: ReadonlySet<string> = new Set([
	'display_name',
	'first_name',
	'username',
	'email',
	'locale',
	'timezone',
]);

function escapeHtmlValue(input: string): string {
	return input
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;')
		.replace(/'/g, '&#39;');
}

function lookupTokenValue(
	parsed: ParsedInlineToken,
	context: InlineTokenContext,
	allowedUserFields: ReadonlySet<string>,
): string | null {
	const { namespace, key } = parsed;

	if (namespace === 'user') {
		if (!context.user || !allowedUserFields.has(key)) {
			return null;
		}
		const val = context.user[key as keyof NonNullable<InlineTokenContext['user']>];
		return typeof val === 'string' ? val : null;
	}

	const bucket =
		namespace === 'site'
			? context.site
			: namespace === 'date'
				? context.date
				: namespace === 'entry'
					? context.entry
					: context.custom?.[namespace];

	if (!bucket || !Object.prototype.hasOwnProperty.call(bucket, key)) {
		return null;
	}

	const val = bucket[key];
	if (val === null || val === undefined) {
		return null;
	}
	if (typeof val === 'string' || typeof val === 'number' || typeof val === 'boolean') {
		return String(val);
	}

	return null;
}

/**
 * Extract unique parsed inline tokens from a string.
 */
export function extractInlineTokens(input: string): ParsedInlineToken[] {
	if (!input.includes('{{')) {
		return [];
	}

	const seen = new Map<string, ParsedInlineToken>();
	INLINE_TOKEN_PATTERN.lastIndex = 0;

	let match: RegExpExecArray | null;
	while ((match = INLINE_TOKEN_PATTERN.exec(input)) !== null) {
		const fullKey = match[1];
		const format = match[2] ?? null;
		const dotPos = fullKey.indexOf('.');
		if (dotPos < 1 || dotPos >= fullKey.length - 1) {
			continue;
		}
		const namespace = fullKey.slice(0, dotPos);
		const key = fullKey.slice(dotPos + 1);
		const token = format ? `${fullKey}|${format}` : fullKey;
		if (!seen.has(token)) {
			seen.set(token, { raw: match[0], token, namespace, key, format });
		}
	}

	return Array.from(seen.values());
}

/**
 * Pure, zero-eval interpolation for inline dynamic data tokens in headless
 * client or SSR contexts. HTML-escapes resolved values by default.
 */
export function resolveInlineTokens(
	input: string,
	context: InlineTokenContext,
	options: ResolveInlineTokensOptions = {},
): string {
	if (!input.includes('{{')) {
		return input;
	}

	const escapeHtml = options.escapeHtml ?? true;
	const preserveUnknown = options.preserveUnknown ?? false;
	const allowedUserFields = options.allowedUserFields ?? DEFAULT_ALLOWED_USER_FIELDS;

	return input.replace(INLINE_TOKEN_PATTERN, (raw, fullKey: string, format?: string) => {
		const dotPos = fullKey.indexOf('.');
		if (dotPos < 1 || dotPos >= fullKey.length - 1) {
			return preserveUnknown ? raw : '';
		}
		const parsed: ParsedInlineToken = {
			raw,
			token: format ? `${fullKey}|${format}` : fullKey,
			namespace: fullKey.slice(0, dotPos),
			key: fullKey.slice(dotPos + 1),
			format: format ?? null,
		};

		const resolved = lookupTokenValue(parsed, context, allowedUserFields);
		if (resolved === null) {
			return preserveUnknown ? raw : '';
		}

		return escapeHtml ? escapeHtmlValue(resolved) : resolved;
	});
}

function isSafeResolvedUrl(url: string): boolean {
	const trimmed = url.trim();
	if (trimmed === '') {
		return true;
	}
	if (/^\/(?!\/)/.test(trimmed)) {
		return !/[\x00-\x1F\x7F\\]/.test(trimmed);
	}
	if (trimmed.startsWith('#') || trimmed.startsWith('?')) {
		return true;
	}
	const lower = trimmed.toLowerCase();
	if (lower.startsWith('mailto:') || lower.startsWith('tel:')) {
		return !/[\x00-\x1F\x7F]/.test(trimmed);
	}
	try {
		const parsed = new URL(trimmed);
		return parsed.protocol === 'https:' || parsed.protocol === 'http:';
	} catch {
		return false;
	}
}

function resolveValueRecursively(
	value: unknown,
	context: InlineTokenContext,
	options: ResolveInlineTokensOptions,
	keyName: string,
): unknown {
	if (typeof value === 'string') {
		if (!value.includes('{{')) {
			return value;
		}
		const lowerKey = keyName.toLowerCase();
		const isPlainUrl = lowerKey === 'url' || lowerKey === 'href' || lowerKey === 'src';
		const resolved = resolveInlineTokens(value, context, {
			...options,
			escapeHtml: isPlainUrl ? false : (options.escapeHtml ?? true),
		});
		if (isPlainUrl) {
			return isSafeResolvedUrl(resolved) ? resolved : '';
		}
		return resolved;
	}

	if (Array.isArray(value)) {
		return value.map((item) => resolveValueRecursively(item, context, options, keyName));
	}

	if (value && typeof value === 'object') {
		const out: Record<string, unknown> = {};
		for (const [k, v] of Object.entries(value)) {
			out[k] = resolveValueRecursively(v, context, options, k);
		}
		return out;
	}

	return value;
}

/**
 * Recursively resolves preserved inline tokens (e.g. `{{user.*}}` returned via
 * `?preserveUserTokens=1`) inside a `DeliveryBlock` tree without mutating the
 * input block.
 */
export function resolveBlockTokens<T extends DeliveryBlock>(
	block: T,
	context: InlineTokenContext,
	options: ResolveInlineTokensOptions = {},
): T {
	const nextProps = block.props
		? (resolveValueRecursively(block.props, context, options, 'props') as T['props'])
		: block.props;

	const nextChildren = Array.isArray((block as { children?: DeliveryBlock[] }).children)
		? (block as { children: DeliveryBlock[] }).children.map((child) =>
				resolveBlockTokens(child, context, options),
			)
		: undefined;

	return {
		...block,
		props: nextProps,
		...(nextChildren !== undefined ? { children: nextChildren } : {}),
	};
}
