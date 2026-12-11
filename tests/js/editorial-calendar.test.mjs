import { describe, expect, test } from 'bun:test';
import {
	classifyBoardColumn,
	combineDateWithTime,
	expandItemsToEvents,
	getMonthGrid,
	getRangeForView,
	getWeekDays,
	groupEventsByDay,
	resolveBoardDropTransition,
} from '../../assets/svelte/admin/routes/editorial/calendarMath.ts';

describe('editorial calendarMath', () => {
	test('getMonthGrid returns 42 cells starting on Sunday', () => {
		const grid = getMonthGrid(2026, 11); // Dec 2026
		expect(grid).toHaveLength(42);
		expect(grid[0].date.getDay()).toBe(0);
		expect(grid.some((c) => c.inMonth && c.dayKey === '2026-12-10')).toBe(true);
	});

	test('getWeekDays returns 7 consecutive days starting on Sunday', () => {
		const days = getWeekDays(new Date(2026, 11, 10)); // Thu Dec 10 2026
		expect(days).toHaveLength(7);
		expect(days[0].dayKey).toBe('2026-12-06');
		expect(days[6].dayKey).toBe('2026-12-12');
	});

	test('getRangeForView stays within 100-day backend cap for all modes', () => {
		const anchor = new Date(2026, 11, 10);
		for (const mode of ['month', 'week', 'agenda']) {
			const { from, to } = getRangeForView(mode, anchor);
			const diffDays = (Date.parse(to) - Date.parse(from)) / 86_400_000;
			expect(diffDays).toBeGreaterThan(0);
			expect(diffDays).toBeLessThanOrEqual(100);
		}
	});

	test('expandItemsToEvents emits separate publish and unpublish events', () => {
		const events = expandItemsToEvents([
			{
				objectType: 'page',
				objectId: 10,
				siteId: 1,
				title: 'Launch',
				lifecycleState: 'scheduled',
				isLive: false,
				supportsUnpublish: true,
				publishAt: '2026-12-15T14:00:00.000Z',
				unpublishAt: '2026-12-20T14:00:00.000Z',
				scheduleAttempts: 0,
				scheduleLastError: null,
				scheduleNextRetryAt: null,
				isHalted: false,
				editorUrl: '/launch?edit=1',
			},
		]);
		expect(events).toHaveLength(2);
		expect(events[0].kind).toBe('publish');
		expect(events[1].kind).toBe('unpublish');
		const grouped = groupEventsByDay(events);
		expect(grouped.size).toBe(2);
	});

	test('combineDateWithTime preserves local time of day', () => {
		const source = new Date(2026, 11, 10, 14, 30, 0, 0).toISOString();
		const moved = new Date(combineDateWithTime('2026-12-18', source));
		expect(moved.getFullYear()).toBe(2026);
		expect(moved.getMonth()).toBe(11);
		expect(moved.getDate()).toBe(18);
		expect(moved.getHours()).toBe(14);
		expect(moved.getMinutes()).toBe(30);
	});

	test('classifyBoardColumn and resolveBoardDropTransition map workflow states', () => {
		const base = {
			objectType: 'page',
			objectId: 1,
			siteId: 1,
			title: 'Test',
			lifecycleState: 'in_review',
			isLive: false,
			supportsUnpublish: true,
			publishAt: null,
			unpublishAt: null,
			scheduleAttempts: 0,
			scheduleLastError: null,
			scheduleNextRetryAt: null,
			isHalted: false,
			editorUrl: null,
		};
		expect(classifyBoardColumn(base)).toBe('in_review');
		expect(classifyBoardColumn({ ...base, isHalted: true })).toBe('halted');
		expect(classifyBoardColumn({ ...base, isLive: true, unpublishAt: '2026-12-20T00:00:00Z' })).toBe('pending_unpublish');
		expect(resolveBoardDropTransition('in_review', 'approved')).toBe('approve');
		expect(resolveBoardDropTransition('approved', 'scheduled')).toBe('__schedule_modal__');
		expect(resolveBoardDropTransition('scheduled', 'approved')).toBe('cancel_schedule');
		expect(resolveBoardDropTransition('halted', 'approved')).toBeNull();
	});

	test('expandItemsToEvents sorts chronologically across differing timezone offsets', () => {
		const events = expandItemsToEvents([
			{
				objectType: 'page',
				objectId: 1,
				siteId: 1,
				title: 'Later UTC',
				lifecycleState: 'scheduled',
				isLive: false,
				supportsUnpublish: true,
				publishAt: '2026-12-15T12:00:00Z',
				unpublishAt: null,
				scheduleAttempts: 0,
				scheduleLastError: null,
				scheduleNextRetryAt: null,
				isHalted: false,
				editorUrl: null,
			},
			{
				objectType: 'page',
				objectId: 2,
				siteId: 1,
				title: 'Earlier with +05:00 offset',
				lifecycleState: 'scheduled',
				isLive: false,
				supportsUnpublish: true,
				publishAt: '2026-12-15T15:00:00+05:00', // 10:00Z — earlier than 12:00Z!
				unpublishAt: null,
				scheduleAttempts: 0,
				scheduleLastError: null,
				scheduleNextRetryAt: null,
				isHalted: false,
				editorUrl: null,
			},
		]);
		expect(events[0].item.objectId).toBe(2);
		expect(events[1].item.objectId).toBe(1);
	});
});
