export type CalendarMode = 'month' | 'week' | 'agenda';

export type BoardColumnKey = 'in_review' | 'approved' | 'scheduled' | 'pending_unpublish' | 'halted';

export interface EditorialScheduledItem {
	objectType: string;
	objectId: number;
	siteId: number;
	title: string | null;
	lifecycleState: string;
	isLive: boolean;
	supportsUnpublish: boolean;
	publishAt: string | null;
	unpublishAt: string | null;
	scheduleAttempts: number;
	scheduleLastError: string | null;
	scheduleNextRetryAt: string | null;
	isHalted: boolean;
	editorUrl: string | null;
	locale?: string | null;
	contentTypeSlug?: string | null;
	releaseIds?: number[];
}

export interface CalendarEvent {
	key: string;
	kind: 'publish' | 'unpublish';
	at: string;
	dayKey: string;
	item: EditorialScheduledItem;
}

export interface MonthCell {
	date: Date;
	dayKey: string;
	inMonth: boolean;
}

export interface WeekDay {
	date: Date;
	dayKey: string;
}

export const BOARD_COLUMNS: ReadonlyArray<{ key: BoardColumnKey; label: string }> = [
	{ key: 'in_review', label: 'In Review' },
	{ key: 'approved', label: 'Approved' },
	{ key: 'scheduled', label: 'Scheduled' },
	{ key: 'pending_unpublish', label: 'Pending Unpublish' },
	{ key: 'halted', label: 'Halted' },
];

export function toLocalDayKey(date: Date): string {
	const y = date.getFullYear();
	const m = String(date.getMonth() + 1).padStart(2, '0');
	const d = String(date.getDate()).padStart(2, '0');
	return `${y}-${m}-${d}`;
}

export function getMonthGrid(year: number, monthIndex: number): MonthCell[] {
	const firstOfMonth = new Date(year, monthIndex, 1);
	const startOffset = firstOfMonth.getDay(); // 0 = Sunday
	const gridStart = new Date(year, monthIndex, 1 - startOffset);
	const cells: MonthCell[] = [];
	for (let i = 0; i < 42; i++) {
		const date = new Date(gridStart.getFullYear(), gridStart.getMonth(), gridStart.getDate() + i);
		cells.push({
			date,
			dayKey: toLocalDayKey(date),
			inMonth: date.getMonth() === monthIndex && date.getFullYear() === year,
		});
	}
	return cells;
}

export function getWeekDays(anchor: Date): WeekDay[] {
	const startOffset = anchor.getDay();
	const weekStart = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate() - startOffset);
	const days: WeekDay[] = [];
	for (let i = 0; i < 7; i++) {
		const date = new Date(weekStart.getFullYear(), weekStart.getMonth(), weekStart.getDate() + i);
		days.push({
			date,
			dayKey: toLocalDayKey(date),
		});
	}
	return days;
}

/**
 * Computes an ISO-8601 UTC [from, to] window for the given calendar view.
 * Always stays well under ScheduledListCriteria::MAX_RANGE_DAYS (100 days).
 */
export function getRangeForView(mode: CalendarMode, anchor: Date): { from: string; to: string } {
	if (mode === 'month') {
		const grid = getMonthGrid(anchor.getFullYear(), anchor.getMonth());
		const first = grid[0].date;
		const last = grid[grid.length - 1].date;
		const fromDate = new Date(first.getFullYear(), first.getMonth(), first.getDate(), 0, 0, 0, 0);
		const toDate = new Date(last.getFullYear(), last.getMonth(), last.getDate(), 23, 59, 59, 999);
		return { from: fromDate.toISOString(), to: toDate.toISOString() };
	}
	if (mode === 'week') {
		const days = getWeekDays(anchor);
		const first = days[0].date;
		const last = days[days.length - 1].date;
		const fromDate = new Date(first.getFullYear(), first.getMonth(), first.getDate(), 0, 0, 0, 0);
		const toDate = new Date(last.getFullYear(), last.getMonth(), last.getDate(), 23, 59, 59, 999);
		return { from: fromDate.toISOString(), to: toDate.toISOString() };
	}
	// Agenda: 60-day window starting from anchor's day
	const fromDate = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate(), 0, 0, 0, 0);
	const toDate = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate() + 60, 23, 59, 59, 999);
	return { from: fromDate.toISOString(), to: toDate.toISOString() };
}

export function expandItemsToEvents(items: EditorialScheduledItem[]): CalendarEvent[] {
	const events: CalendarEvent[] = [];
	for (const item of items) {
		if (item.publishAt) {
			const d = new Date(item.publishAt);
			if (!Number.isNaN(d.getTime())) {
				events.push({
					key: `${item.objectType}:${item.objectId}:publish`,
					kind: 'publish',
					at: item.publishAt,
					dayKey: toLocalDayKey(d),
					item,
				});
			}
		}
		if (item.unpublishAt) {
			const d = new Date(item.unpublishAt);
			if (!Number.isNaN(d.getTime())) {
				events.push({
					key: `${item.objectType}:${item.objectId}:unpublish`,
					kind: 'unpublish',
					at: item.unpublishAt,
					dayKey: toLocalDayKey(d),
					item,
				});
			}
		}
	}
	events.sort((a, b) => Date.parse(a.at) - Date.parse(b.at));
	return events;
}

export function groupEventsByDay(events: CalendarEvent[]): Map<string, CalendarEvent[]> {
	const map = new Map<string, CalendarEvent[]>();
	for (const ev of events) {
		const bucket = map.get(ev.dayKey) ?? [];
		bucket.push(ev);
		map.set(ev.dayKey, bucket);
	}
	return map;
}

/**
 * Combines a target local day key (YYYY-MM-DD) with the local time-of-day from sourceIso
 * (defaulting to 09:00 local time if sourceIso is null/invalid), returning an ISO-8601 UTC string.
 */
export function combineDateWithTime(targetDayKey: string, sourceIso: string | null): string {
	const [yearStr, monthStr, dayStr] = targetDayKey.split('-');
	const year = Number(yearStr);
	const month = Number(monthStr) - 1;
	const day = Number(dayStr);

	let hours = 9;
	let minutes = 0;
	let seconds = 0;
	if (sourceIso) {
		const src = new Date(sourceIso);
		if (!Number.isNaN(src.getTime())) {
			hours = src.getHours();
			minutes = src.getMinutes();
			seconds = src.getSeconds();
		}
	}

	const combined = new Date(year, month, day, hours, minutes, seconds, 0);
	return combined.toISOString();
}

export function classifyBoardColumn(item: EditorialScheduledItem): BoardColumnKey | null {
	if (item.isHalted) {
		return 'halted';
	}
	if (item.isLive && item.unpublishAt) {
		return 'pending_unpublish';
	}
	if (item.lifecycleState === 'in_review' || item.lifecycleState === 'approved' || item.lifecycleState === 'scheduled') {
		return item.lifecycleState;
	}
	return null;
}

/**
 * Maps a Kanban column drag-drop to the publishing workflow transition name,
 * or '__schedule_modal__' when dropping onto `scheduled` (requires a timestamp),
 * or null if no direct transition is defined.
 */
export function resolveBoardDropTransition(
	fromCol: BoardColumnKey,
	toCol: BoardColumnKey,
): string | '__schedule_modal__' | null {
	if (fromCol === toCol) {
		return null;
	}
	if (toCol === 'scheduled' && (fromCol === 'in_review' || fromCol === 'approved')) {
		return '__schedule_modal__';
	}
	if (fromCol === 'in_review' && toCol === 'approved') {
		return 'approve';
	}
	if (fromCol === 'approved' && toCol === 'in_review') {
		return 'request_changes';
	}
	if (fromCol === 'scheduled' && toCol === 'approved') {
		return 'cancel_schedule';
	}
	return null;
}
