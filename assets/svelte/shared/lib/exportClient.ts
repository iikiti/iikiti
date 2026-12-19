export type ExportFormat = 'csv' | 'xlsx' | 'json';
export type ExportMode = 'all' | 'selected' | 'filtered';
export type ExportFieldType = 'string' | 'int' | 'float' | 'bool' | 'datetime' | 'enum';

export interface ExportOperatorMeta {
	value: string;
	label: string;
	unary: boolean;
	multi: boolean;
}

export interface ExportFieldMeta {
	key: string;
	label: string;
	type: ExportFieldType;
	filterable: boolean;
	defaultSelected: boolean;
	enumValues: string[];
	operators: ExportOperatorMeta[];
}

export interface ExportDatasetMeta {
	key: string;
	label: string;
	group: string;
	description: string;
	pluginSlug: string | null;
	siteScoped: boolean;
	maxRows: number;
	supportsSelection: boolean;
	selectionKeyLabel: string;
	fields: ExportFieldMeta[];
}

export interface ConditionRuleNode {
	field: string;
	operator: string;
	value?: unknown;
}

export interface ConditionGroupNode {
	combinator: 'and' | 'or';
	items: Array<ConditionRuleNode | ConditionGroupNode>;
}

export interface ExportPreviewResponse {
	dataset: string;
	label: string;
	totalMatching: number;
	maxRows: number;
	truncated: boolean;
	columns: Array<{ key: string; label: string }>;
	sampleRows: Array<Array<string | number | boolean | null>>;
}

export interface ExportApiLike {
	getToken?: () => string | null;
	getSiteHost?: () => string | null;
	get?: <T = any>(path: string) => Promise<T>;
	post?: <T = any>(path: string, body?: unknown) => Promise<T>;
}

export interface ExportRequestPayload {
	dataset: string;
	format: ExportFormat;
	mode: ExportMode;
	selectedIds?: number[];
	conditions?: ConditionGroupNode | null;
	columns?: string[];
}

export const MAX_CONDITION_DEPTH = 3;

export function isConditionGroup(node: ConditionRuleNode | ConditionGroupNode): node is ConditionGroupNode {
	return 'combinator' in node && 'items' in node;
}

export function createEmptyGroup(combinator: 'and' | 'or' = 'and'): ConditionGroupNode {
	return { combinator, items: [] };
}

export function createDefaultRule(fields: ExportFieldMeta[]): ConditionRuleNode {
	const first = fields.find((f) => f.filterable) ?? fields[0];
	const firstOp = first?.operators?.[0]?.value ?? 'eq';
	return {
		field: first?.key ?? 'id',
		operator: firstOp,
		value: first?.type === 'bool' ? true : first?.type === 'enum' ? (first.enumValues[0] ?? '') : '',
	};
}

export function countRules(group: ConditionGroupNode): number {
	let total = 0;
	for (const item of group.items) {
		if (isConditionGroup(item)) {
			total += countRules(item);
		} else {
			total += 1;
		}
	}
	return total;
}

export function buildExportHeaders(api?: ExportApiLike): Record<string, string> {
	const headers: Record<string, string> = {};
	const token = api?.getToken?.();
	if (token) {
		headers['X-AUTH-TOKEN'] = token;
	}
	const siteHost = api?.getSiteHost?.();
	if (siteHost) {
		headers['X-SITE-HOST'] = siteHost;
	}
	return headers;
}

function extractFilenameFromDisposition(header: string | null, fallback: string): string {
	if (!header) return fallback;
	const match = /filename="([^"]+)"/i.exec(header);
	if (match?.[1]) return match[1];
	const unquoted = /filename=([^;\s]+)/i.exec(header);
	return unquoted?.[1] ?? fallback;
}

async function extractErrorMessage(res: Response, fallback: string): Promise<string> {
	try {
		const contentType = res.headers.get('Content-Type') ?? '';
		if (contentType.includes('application/json')) {
			const data = await res.json();
			if (typeof data?.error === 'string' && data.error.trim() !== '') {
				return data.error;
			}
		} else {
			const text = (await res.text()).trim();
			if (text !== '' && text.length < 240) {
				return text;
			}
		}
	} catch {
		// Ignore parse errors and return fallback.
	}
	if (res.status === 429) {
		return 'Export rate limit exceeded. Please wait a moment and try again.';
	}
	return `${fallback} (HTTP ${res.status}).`;
}

export async function fetchExportDatasets(api?: ExportApiLike): Promise<ExportDatasetMeta[]> {
	const headers = buildExportHeaders(api);
	const res = await fetch('/api/admin/exports/datasets', {
		method: 'GET',
		credentials: 'same-origin',
		headers,
	});
	if (!res.ok) {
		throw new Error(await extractErrorMessage(res, 'Failed to load export datasets'));
	}
	const data = await res.json();
	return Array.isArray(data?.datasets) ? data.datasets : [];
}

export async function previewExport(
	payload: Omit<ExportRequestPayload, 'format'>,
	api?: ExportApiLike,
): Promise<ExportPreviewResponse> {
	const headers: Record<string, string> = {
		'Content-Type': 'application/json',
		...buildExportHeaders(api),
	};
	const res = await fetch('/api/admin/exports/preview', {
		method: 'POST',
		credentials: 'same-origin',
		headers,
		body: JSON.stringify({ ...payload, format: 'csv' }),
	});
	if (!res.ok) {
		throw new Error(await extractErrorMessage(res, 'Preview failed'));
	}
	return await res.json();
}

export async function downloadExport(
	payload: ExportRequestPayload,
	api?: ExportApiLike,
): Promise<string> {
	const headers: Record<string, string> = {
		'Content-Type': 'application/json',
		...buildExportHeaders(api),
	};
	const res = await fetch('/api/admin/exports/download', {
		method: 'POST',
		credentials: 'same-origin',
		headers,
		body: JSON.stringify(payload),
	});
	if (!res.ok) {
		throw new Error(await extractErrorMessage(res, 'Export download failed'));
	}
	const fallbackName = `${payload.dataset.replace(/[:/]/g, '-')}-export.${payload.format}`;
	const filename = extractFilenameFromDisposition(res.headers.get('Content-Disposition'), fallbackName);
	const blob = await res.blob();
	const url = URL.createObjectURL(blob);
	try {
		const a = document.createElement('a');
		a.href = url;
		a.download = filename;
		document.body.appendChild(a);
		a.click();
		a.remove();
	} finally {
		URL.revokeObjectURL(url);
	}
	return filename;
}
