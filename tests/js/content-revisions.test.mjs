import { describe, expect, it } from 'bun:test';
import {
	computeWordDiff,
	formatAuthor,
	formatKindMeta,
	toggleAllMatches,
	toggleMatchSelection,
} from '../../assets/svelte/shared/revisions/diffHelpers.js';

describe('content revisions helpers', () => {
	it('formats kind badges and redacted author fallback', () => {
		expect(formatKindMeta('publish')).toEqual({ label: 'Published', tone: 'success' });
		expect(formatKindMeta('replace')).toEqual({ label: 'Search & replace', tone: 'info' });
		expect(formatAuthor('alice')).toBe('alice');
		expect(formatAuthor(null)).toBe('Redacted user');
		expect(formatAuthor('  ')).toBe('Redacted user');
	});

	it('computes lazy word-level diffs via the diff package', async () => {
		const parts = await computeWordDiff('Hello old world', 'Hello new world');
		expect(parts.some((p) => p.removed && p.value.includes('old'))).toBe(true);
		expect(parts.some((p) => p.added && p.value.includes('new'))).toBe(true);
	});

	it('toggles individual and bulk match selections immutably', () => {
		const initial = new Set(['m1']);
		const added = toggleMatchSelection(initial, 'm2', true);
		expect(initial.has('m2')).toBe(false);
		expect(added.has('m2')).toBe(true);

		const all = toggleAllMatches(new Set(), [{ matchId: 'a' }, { matchId: 'b' }], true);
		expect(Array.from(all)).toEqual(['a', 'b']);

		const cleared = toggleAllMatches(all, [{ matchId: 'a' }], false);
		expect(Array.from(cleared)).toEqual(['b']);
	});
});
