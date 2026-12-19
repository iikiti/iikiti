import { describe, expect, test } from 'bun:test';
import { isSafeRelativeUrl } from '../../plugins/iikiti-events/assets/frontend/index';

describe('iikiti-events frontend helpers', () => {
	test('isSafeRelativeUrl accepts safe root-relative paths and rejects external/protocol-relative URLs', () => {
		expect(isSafeRelativeUrl('/events/summit.ics')).toBe(true);
		expect(isSafeRelativeUrl('/checkout')).toBe(true);
		expect(isSafeRelativeUrl('//evil.example/x')).toBe(false);
		expect(isSafeRelativeUrl('javascript:alert(1)')).toBe(false);
		expect(isSafeRelativeUrl('https://evil.example/x')).toBe(false);
		expect(isSafeRelativeUrl('/\\evil.example')).toBe(false);
		expect(isSafeRelativeUrl(null)).toBe(false);
	});
});
