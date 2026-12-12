import { describe, expect, it } from 'bun:test';
import {
	containsDynamicVariableToken,
	formatTokenString,
	htmlToTokens,
	tokensToHtml,
} from '../../assets/svelte/shared/DynamicVariableNode.js';

describe('DynamicVariableNode token helpers', () => {
	const catalog = [
		{ fullKey: 'business.primary.phone', label: 'Primary Phone' },
		{ fullKey: 'location.hq.address', label: 'HQ Address' },
	];

	it('formats canonical tokens with optional format modifier', () => {
		expect(formatTokenString('business.primary.phone')).toBe('{{business.primary.phone}}');
		expect(formatTokenString('business.primary.phone', 'plain')).toBe('{{business.primary.phone}}');
		expect(formatTokenString('business.primary.phone', 'tel')).toBe('{{business.primary.phone|tel}}');
	});

	it('detects dynamic variable tokens in strings', () => {
		expect(containsDynamicVariableToken('Call {{business.primary.phone}} today')).toBe(true);
		expect(containsDynamicVariableToken('No tokens here')).toBe(false);
	});

	it('round-trips canonical tokens through chip HTML and back', () => {
		const input = 'Call {{business.primary.phone|tel}} or visit {{location.hq.address}}.';
		const html = tokensToHtml(input, catalog, true);
		expect(html).toContain('data-dynamic-var="business.primary.phone"');
		expect(html).toContain('data-dynamic-var-format="tel"');
		expect(html).toContain('Primary Phone (tel)');
		expect(html).toContain('HQ Address');

		const restored = htmlToTokens(html);
		expect(restored).toBe(input);
	});
});
