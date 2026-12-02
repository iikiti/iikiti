/**
 * Converts a UTC ISO-8601 timestamp string into a local `YYYY-MM-DDTHH:mm` string
 * suitable for `<input type="datetime-local">`.
 */
export function toLocalDateTimeInput(isoUtc: string | null | undefined): string {
	if (!isoUtc) return '';
	const date = new Date(isoUtc);
	if (Number.isNaN(date.getTime())) return '';

	const pad = (n: number): string => String(n).padStart(2, '0');
	const yyyy = date.getFullYear();
	const mm = pad(date.getMonth() + 1);
	const dd = pad(date.getDate());
	const hh = pad(date.getHours());
	const min = pad(date.getMinutes());

	return `${yyyy}-${mm}-${dd}T${hh}:${min}`;
}

/**
 * Converts a `<input type="datetime-local">` value (`YYYY-MM-DDTHH:mm`)
 * in the user's local timezone into a UTC ISO-8601 string.
 */
export function fromLocalDateTimeInput(localValue: string | null | undefined): string | null {
	if (!localValue || !localValue.trim()) return null;
	const date = new Date(localValue.trim());
	if (Number.isNaN(date.getTime())) return null;

	return date.toISOString();
}

/**
 * Formats a UTC ISO-8601 timestamp into a localized human-readable date/time string.
 */
export function formatLocalDateTime(isoUtc: string | null | undefined): string {
	if (!isoUtc) return '—';
	const date = new Date(isoUtc);
	if (Number.isNaN(date.getTime())) return '—';

	return date.toLocaleString();
}
