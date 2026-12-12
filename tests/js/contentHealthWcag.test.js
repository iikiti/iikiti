import { describe, expect, test } from 'bun:test';
import { runWcagChecks } from '../../plugins/iikiti-content-health/assets/editor/wcag/checks.js';
import { contrastRatio, compositeOver, parseCssColor } from '../../plugins/iikiti-content-health/assets/editor/wcag/colorContrastCheck.js';
import { registerPrePublishHook, unregisterPrePublishHook, runPrePublishHooks } from '../../assets/svelte/editor/prePublishHooks.js';

describe('Content Health WCAG 2.2 AA & Pre-Publish Hooks', () => {
	test('computes WCAG 2.2 contrast ratios and alpha compositing accurately', () => {
		const black = parseCssColor('rgb(0, 0, 0)');
		const white = parseCssColor('rgb(255, 255, 255)');
		expect(contrastRatio(black, white)).toBeCloseTo(21, 1);

		const halfBlack = parseCssColor('rgba(0, 0, 0, 0.5)');
		const composited = compositeOver(halfBlack, white);
		expect(Math.round(composited.r)).toBe(128);
	});

	test('flags heading skips, missing DAM alt text, empty buttons, and missing form labels', () => {
		const tree = {
			main: [
				{ id: 'h1', type: 'heading', content: { level: 2, text: 'Title' } },
				{ id: 'h2', type: 'heading', content: { level: 4, text: 'Skipped' } },
				{ id: 'i1', type: 'image', content: { alt: '', decorative: false, source: { url: '/x.jpg' } } },
				{ id: 'i2', type: 'image', content: { alt: '', decorative: true, source: { url: '/y.jpg' } } },
				{ id: 'btn', type: 'button', content: { text: '' } },
				{ id: 'inp', type: 'input', content: { label: '', name: 'q' } },
			],
		};

		const findings = runWcagChecks(tree);
		const codes = findings.map((f) => f.code);
		expect(codes).toContain('wcag_heading_skip');
		expect(codes).toContain('wcag_missing_alt');
		expect(codes).toContain('wcag_empty_button');
		expect(codes).toContain('wcag_missing_form_label');
		expect(findings.length).toBe(4);
	});

	test('prePublishHooks registry blocks when a hook returns block', async () => {
		registerPrePublishHook({
			id: 'test-blocker',
			order: 10,
			run: async () => ({ status: 'block', summary: 'Blocked by test' }),
		});
		const res = await runPrePublishHooks({ action: 'publish' });
		expect(res.proceed).toBe(false);
		expect(res.blockedBy).toBe('test-blocker');
		unregisterPrePublishHook('test-blocker');
	});
});
