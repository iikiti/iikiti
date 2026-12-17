export type SortDirection = 'asc' | 'desc';

export interface SortSpec {
	key: string;
	direction: SortDirection;
}

export interface DataTableColumnDef<T = any> {
	key: string;
	label: string;
	sortable?: boolean;
	sortKey?: string;
	sortValue?: (row: T) => unknown;
	optional?: boolean;
	defaultVisible?: boolean;
}

const STORAGE_PREFIX = 'iikiti_dt_v1_';
const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

/**
 * Updates the active sort list when a column header is clicked.
 *
 * - Plain click: toggles `asc` <-> `desc` if `key` is the sole active sort;
 *   otherwise replaces the sort list with `[{ key, direction: 'asc' }]`.
 * - Shift+click: appends `{ key, direction: 'asc' }` if absent; toggles `'asc'` -> `'desc'`
 *   if ascending; removes `key` if descending.
 */
export function toggleSort(current: SortSpec[], key: string, shiftKey: boolean): SortSpec[] {
	if (!shiftKey) {
		if (current.length === 1 && current[0].key === key) {
			return [{ key, direction: current[0].direction === 'asc' ? 'desc' : 'asc' }];
		}
		return [{ key, direction: 'asc' }];
	}

	const idx = current.findIndex((s) => s.key === key);
	if (idx === -1) {
		return [...current, { key, direction: 'asc' }];
	}
	if (current[idx].direction === 'asc') {
		return current.map((s, i) => (i === idx ? { ...s, direction: 'desc' } : s));
	}
	return current.filter((_, i) => i !== idx);
}

/**
 * Serializes active sorts into the backend `?sort=colA:asc,colB:desc` format.
 */
export function serializeSortParam(sorts: SortSpec[]): string {
	return sorts.map((s) => `${s.key}:${s.direction}`).join(',');
}

/**
 * Compares two cell values with null/undefined always sorted last regardless of direction.
 */
function compareValues(a: unknown, b: unknown, direction: SortDirection): number {
	const aNull = a === null || a === undefined || a === '' || (typeof a === 'number' && Number.isNaN(a));
	const bNull = b === null || b === undefined || b === '' || (typeof b === 'number' && Number.isNaN(b));
	if (aNull && bNull) return 0;
	if (aNull) return 1;
	if (bNull) return -1;

	const mult = direction === 'asc' ? 1 : -1;

	if (typeof a === 'number' && typeof b === 'number') {
		return (a - b) * mult;
	}
	if (typeof a === 'boolean' && typeof b === 'boolean') {
		return (Number(a) - Number(b)) * mult;
	}
	if (a instanceof Date && b instanceof Date) {
		return (a.getTime() - b.getTime()) * mult;
	}

	const aStr = Array.isArray(a) ? a.join(', ') : String(a);
	const bStr = Array.isArray(b) ? b.join(', ') : String(b);
	return collator.compare(aStr, bStr) * mult;
}

/**
 * Stable multi-column client-side sort in priority order (`sorts[0]`, then `sorts[1]`, …).
 */
export function sortRows<T>(rows: T[], sorts: SortSpec[], columns: DataTableColumnDef<T>[]): T[] {
	if (!sorts.length || rows.length <= 1) {
		return rows;
	}

	const colMap = new Map<string, DataTableColumnDef<T>>();
	for (const col of columns) {
		colMap.set(col.sortKey ?? col.key, col);
		colMap.set(col.key, col);
	}

	return [...rows].sort((a, b) => {
		for (const spec of sorts) {
			const col = colMap.get(spec.key);
			const aVal = col?.sortValue ? col.sortValue(a) : (a as any)?.[col?.key ?? spec.key];
			const bVal = col?.sortValue ? col.sortValue(b) : (b as any)?.[col?.key ?? spec.key];
			const cmp = compareValues(aVal, bVal, spec.direction);
			if (cmp !== 0) {
				return cmp;
			}
		}
		return 0;
	});
}

/**
 * Slices a client-side array into the requested page, guarding against `itemsPerPage <= 0`.
 */
export function paginateRows<T>(
	rows: T[],
	page: number,
	itemsPerPage: number,
): { items: T[]; totalItems: number; totalPages: number; currentPage: number; itemsPerPage: number } {
	const safePerPage = Math.max(1, Math.floor(itemsPerPage) || 25);
	const totalItems = rows.length;
	const totalPages = Math.max(1, Math.ceil(totalItems / safePerPage));
	const currentPage = Math.max(1, Math.min(Math.floor(page) || 1, totalPages));
	const start = (currentPage - 1) * safePerPage;

	return {
		items: rows.slice(start, start + safePerPage),
		totalItems,
		totalPages,
		currentPage,
		itemsPerPage: safePerPage,
	};
}

/**
 * Returns a bounded list of page numbers and `'ellipsis'` markers for pagination controls.
 */
export function getPaginationWindow(currentPage: number, totalPages: number): Array<number | 'ellipsis'> {
	if (totalPages <= 7) {
		return Array.from({ length: totalPages }, (_, i) => i + 1);
	}

	const pages: Array<number | 'ellipsis'> = [1];
	const left = Math.max(2, currentPage - 1);
	const right = Math.min(totalPages - 1, currentPage + 1);

	if (left > 2) {
		pages.push('ellipsis');
	}
	for (let p = left; p <= right; p++) {
		pages.push(p);
	}
	if (right < totalPages - 1) {
		pages.push('ellipsis');
	}
	pages.push(totalPages);

	return pages;
}

/**
 * Loads persisted optional column visibility from `localStorage` (resilient to quota/private-mode errors).
 */
export function loadColumnVisibility(tableId: string | undefined): Record<string, boolean> {
	if (!tableId || typeof localStorage === 'undefined') {
		return {};
	}
	try {
		const raw = localStorage.getItem(`${STORAGE_PREFIX}${tableId}`);
		if (!raw) return {};
		const parsed = JSON.parse(raw);
		if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
			return {};
		}
		const clean: Record<string, boolean> = {};
		for (const [k, v] of Object.entries(parsed)) {
			if (typeof v === 'boolean') {
				clean[k] = v;
			}
		}
		return clean;
	} catch {
		return {};
	}
}

/**
 * Saves optional column visibility to `localStorage` (resilient to quota/private-mode errors).
 */
export function saveColumnVisibility(tableId: string | undefined, visibility: Record<string, boolean>): void {
	if (!tableId || typeof localStorage === 'undefined') {
		return;
	}
	try {
		localStorage.setItem(`${STORAGE_PREFIX}${tableId}`, JSON.stringify(visibility));
	} catch {
		// Ignore storage errors in restricted environments.
	}
}
