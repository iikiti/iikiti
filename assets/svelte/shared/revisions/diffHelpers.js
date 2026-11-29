/**
 * Pure helpers for revision timelines, lazy word-level diffing, and Search &
 * Replace match selection. Kept framework-free so `bun test` can cover them directly.
 */

const KIND_META = {
	autosave: { label: 'Autosave', tone: 'neutral' },
	checkpoint: { label: 'Checkpoint', tone: 'info' },
	publish: { label: 'Published', tone: 'success' },
	settings_publish: { label: 'Settings published', tone: 'success' },
	restore: { label: 'Restored', tone: 'warning' },
	replace: { label: 'Search & replace', tone: 'info' },
	import: { label: 'Imported', tone: 'neutral' },
};

/** @param {string} kind */
export function formatKindMeta(kind) {
	return KIND_META[kind] ?? { label: kind, tone: 'neutral' };
}

/** @param {string | null | undefined} authorLabel */
export function formatAuthor(authorLabel) {
	return authorLabel && String(authorLabel).trim() !== '' ? String(authorLabel) : 'Redacted user';
}

/**
 * Lazy-loads the `diff` package only when a user opens a text diff.
 * @param {string} fromText
 * @param {string} toText
 * @returns {Promise<Array<{ value: string, added?: boolean, removed?: boolean }>>}
 */
export async function computeWordDiff(fromText, toText) {
	const { diffWords } = await import('diff');
	return diffWords(String(fromText ?? ''), String(toText ?? ''));
}

/**
 * @param {Set<string>} selected
 * @param {string} matchId
 * @param {boolean} checked
 * @returns {Set<string>}
 */
export function toggleMatchSelection(selected, matchId, checked) {
	const next = new Set(selected);
	if (checked) next.add(matchId);
	else next.delete(matchId);
	return next;
}

/**
 * @param {Set<string>} selected
 * @param {Array<{ matchId: string }>} matches
 * @param {boolean} checked
 * @returns {Set<string>}
 */
export function toggleAllMatches(selected, matches, checked) {
	const next = new Set(selected);
	for (const m of matches) {
		if (checked) next.add(m.matchId);
		else next.delete(m.matchId);
	}
	return next;
}
