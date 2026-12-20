import { describe, expect, test } from 'bun:test';
import { styleDeclarations } from '../../assets/svelte/editor/styleValues.js';

describe('styleValues font-family and font-style normalization', () => {
	test('accepts safe font stacks and design token references', () => {
		expect(styleDeclarations({ fontFamily: 'Open Sans, sans-serif' })).toEqual([
			['font-family', "'Open Sans', sans-serif"],
		]);
		expect(styleDeclarations({ fontFamily: 'var(--iikiti-dt-font-sans)' })).toEqual([
			['font-family', 'var(--iikiti-dt-font-sans)'],
		]);
		expect(styleDeclarations({ fontFamily: "'Inter', ui-sans-serif, system-ui, -apple-system, sans-serif" })).toEqual([
			['font-family', "'Inter', ui-sans-serif, system-ui, -apple-system, sans-serif"],
		]);
		expect(styleDeclarations({ fontStyle: 'Italic' })).toEqual([
			['font-style', 'italic'],
		]);
	});

	test('rejects double quotes and CSS injection payloads', () => {
		expect(styleDeclarations({ fontFamily: '"Inter", sans-serif' })).toEqual([]);
		expect(styleDeclarations({ fontFamily: 'Inter; background: url(https://evil.test)' })).toEqual([]);
		expect(styleDeclarations({ fontFamily: '</style><script>alert(1)</script>' })).toEqual([]);
		expect(styleDeclarations({ fontFamily: 'var(--arbitrary-token)' })).toEqual([]);
		expect(styleDeclarations({ fontStyle: 'bold' })).toEqual([]);
	});
});
