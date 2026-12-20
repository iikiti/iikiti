import { describe, expect, test } from 'bun:test';
import type { TextBlock } from '../types.ts';
import { extractInlineTokens, resolveBlockTokens, resolveInlineTokens } from './index.ts';

describe('inline dynamic tokens SDK helper', () => {
	test('extracts unique tokens with optional format', () => {
		const tokens = extractInlineTokens('Hi {{user.first_name}} ({{user.first_name}}) — {{date.today|iso}}');
		expect(tokens.map((t) => t.token)).toEqual(['user.first_name', 'date.today|iso']);
		expect(tokens[1]?.namespace).toBe('date');
		expect(tokens[1]?.key).toBe('today');
		expect(tokens[1]?.format).toBe('iso');
	});

	test('HTML-escapes resolved values by default (zero XSS)', () => {
		const result = resolveInlineTokens('Hello {{user.display_name}}!', {
			user: { display_name: '<script>alert(1)</script>' },
		});
		expect(result).toBe('Hello &lt;script&gt;alert(1)&lt;/script&gt;!');
	});

	test('blocks non-allowlisted user fields fail-closed', () => {
		const result = resolveInlineTokens('Secret: {{user.password}} {{user.first_name}}', {
			user: { first_name: 'Ada', password: 'nope' } as Record<string, string>,
		});
		expect(result).toBe('Secret:  Ada');
	});

	test('resolves preserved tokens recursively across delivery blocks without mutating input', () => {
		const block: TextBlock = {
			id: 'b1',
			type: 'text',
			props: { html: '<p>Welcome, {{user.first_name}}!</p>' },
		};
		const resolved = resolveBlockTokens(block, { user: { first_name: 'Grace' } });
		expect(resolved.props.html).toBe('<p>Welcome, Grace!</p>');
		expect(block.props.html).toBe('<p>Welcome, {{user.first_name}}!</p>');
	});

	test('strips unsafe javascript: URLs after token interpolation', () => {
		const block = {
			id: 'b2',
			type: 'link',
			props: { href: 'javascript:{{user.username}}', url: '/members/{{user.username}}' },
		} as unknown as TextBlock;
		const resolved = resolveBlockTokens(block, { user: { username: 'alert(1)' } });
		expect((resolved.props as Record<string, unknown>).href).toBe('');
		expect((resolved.props as Record<string, unknown>).url).toBe('/members/alert(1)');
	});
});
