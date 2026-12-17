import { describe, expect, test } from 'bun:test';
import {
	getPaginationWindow,
	paginateRows,
	serializeSortParam,
	sortRows,
	toggleSort,
} from '../../assets/svelte/shared/lib/dataTable';

describe('dataTable utilities', () => {
	test('toggleSort handles plain click and Shift+click multi-column sort', () => {
		let sorts = toggleSort([], 'username', false);
		expect(sorts).toEqual([{ key: 'username', direction: 'asc' }]);

		// Plain click on same sole column toggles direction
		sorts = toggleSort(sorts, 'username', false);
		expect(sorts).toEqual([{ key: 'username', direction: 'desc' }]);

		// Shift+click adds secondary sort
		sorts = toggleSort(sorts, 'lastLoginAt', true);
		expect(sorts).toEqual([
			{ key: 'username', direction: 'desc' },
			{ key: 'lastLoginAt', direction: 'asc' },
		]);

		// Shift+click on existing asc toggles to desc
		sorts = toggleSort(sorts, 'lastLoginAt', true);
		expect(sorts).toEqual([
			{ key: 'username', direction: 'desc' },
			{ key: 'lastLoginAt', direction: 'desc' },
		]);

		// Shift+click on existing desc removes it
		sorts = toggleSort(sorts, 'lastLoginAt', true);
		expect(sorts).toEqual([{ key: 'username', direction: 'desc' }]);

		// Plain click on a different column replaces the sort list
		sorts = toggleSort(sorts, 'id', false);
		expect(sorts).toEqual([{ key: 'id', direction: 'asc' }]);
	});

	test('sortRows applies multi-column precedence with nulls last', () => {
		const rows = [
			{ id: 1, group: 'B', score: 10 },
			{ id: 2, group: 'A', score: null },
			{ id: 3, group: 'A', score: 20 },
			{ id: 4, group: 'A', score: 5 },
		];
		const cols = [
			{ key: 'group', label: 'Group' },
			{ key: 'score', label: 'Score' },
		];

		const sorted = sortRows(
			rows,
			[
				{ key: 'group', direction: 'asc' },
				{ key: 'score', direction: 'desc' },
			],
			cols,
		);

		expect(sorted.map((r) => r.id)).toEqual([3, 4, 2, 1]);
	});

	test('paginateRows guards against zero itemsPerPage and clamps page', () => {
		const rows = Array.from({ length: 60 }, (_, i) => i + 1);
		const page2 = paginateRows(rows, 2, 25);
		expect(page2.currentPage).toBe(2);
		expect(page2.totalPages).toBe(3);
		expect(page2.items.length).toBe(25);
		expect(page2.items[0]).toBe(26);

		const zeroGuard = paginateRows([], 1, 0);
		expect(zeroGuard.totalPages).toBe(1);
		expect(zeroGuard.currentPage).toBe(1);
	});

	test('serializeSortParam formats multi-column sorts', () => {
		expect(
			serializeSortParam([
				{ key: 'username', direction: 'asc' },
				{ key: 'lastLoginAt', direction: 'desc' },
			]),
		).toBe('username:asc,lastLoginAt:desc');
	});

	test('getPaginationWindow bounds large page counts with ellipses', () => {
		expect(getPaginationWindow(1, 5)).toEqual([1, 2, 3, 4, 5]);
		expect(getPaginationWindow(10, 50)).toEqual([1, 'ellipsis', 9, 10, 11, 'ellipsis', 50]);
	});

	test('sortRows sorts NaN values last', () => {
		const rows = [
			{ id: 1, n: Number.NaN },
			{ id: 2, n: 10 },
			{ id: 3, n: 2 },
		];
		const sorted = sortRows(rows, [{ key: 'n', direction: 'asc' }], [{ key: 'n', label: 'N' }]);
		expect(sorted.map((r) => r.id)).toEqual([3, 2, 1]);
	});
});
