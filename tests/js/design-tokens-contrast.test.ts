import { describe, expect, test } from 'bun:test';
import { contrastRatio, contrastRatioRaw, evaluateSemanticContrast, resolveColorRef } from '../../plugins/iikiti-design-tokens/assets/admin/contrast';

describe('Design Tokens WCAG 2.1 contrast utility', () => {
	test('computes black on white as 21:1', () => {
		expect(contrastRatio('#000000', '#ffffff')).toBe(21);
	});

	test('evaluates AA threshold on unrounded ratio matching PHP WcagContrastChecker', () => {
		// #767676 on #ffffff is ~4.54:1 (passes AA); #777777 on #ffffff is ~4.478:1 (fails AA)
		const rawFail = contrastRatioRaw('#777777', '#ffffff');
		expect(rawFail).toBeLessThan(4.5);
		const res = evaluateSemanticContrast(
			{ text: '#777777', bg: '#ffffff', surface: '#ffffff' },
			{ text: '#f2f5f0', bg: '#121916', surface: '#1c2621' },
		);
		expect(res.passingAa).toBe(false);
	});

	test('resolves palette references cleanly', () => {
		const resolved = resolveColorRef('{palette.primary.600}', { primary: { '600': '#165b4a' } });
		expect(resolved).toBe('#165b4a');
	});
});
