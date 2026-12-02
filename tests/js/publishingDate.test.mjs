import { describe, expect, it } from 'bun:test';
import {
	toLocalDateTimeInput,
	fromLocalDateTimeInput,
	formatLocalDateTime,
} from '../../assets/svelte/shared/lib/publishingDate.ts';

describe('publishingDate helpers', () => {
	it('returns empty string for null, undefined, or invalid dates in toLocalDateTimeInput', () => {
		expect(toLocalDateTimeInput(null)).toBe('');
		expect(toLocalDateTimeInput(undefined)).toBe('');
		expect(toLocalDateTimeInput('')).toBe('');
		expect(toLocalDateTimeInput('not-a-date')).toBe('');
	});

	it('round-trips a UTC ISO string through local datetime-local format', () => {
		const iso = '2026-12-15T14:30:00.000Z';
		const local = toLocalDateTimeInput(iso);
		expect(local).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/);
		const backToIso = fromLocalDateTimeInput(local);
		expect(backToIso).toBe(iso);
	});

	it('returns null for empty or invalid input in fromLocalDateTimeInput', () => {
		expect(fromLocalDateTimeInput('')).toBeNull();
		expect(fromLocalDateTimeInput('   ')).toBeNull();
		expect(fromLocalDateTimeInput(null)).toBeNull();
		expect(fromLocalDateTimeInput('invalid')).toBeNull();
	});

	it('formats valid timestamps and returns em-dash for empty/invalid in formatLocalDateTime', () => {
		expect(formatLocalDateTime(null)).toBe('—');
		expect(formatLocalDateTime(undefined)).toBe('—');
		expect(formatLocalDateTime('bad')).toBe('—');
		expect(formatLocalDateTime('2026-12-15T14:30:00.000Z')).not.toBe('—');
	});
});
