import { afterEach, expect, test } from 'bun:test';
import { interceptors as undiciInterceptors } from 'undici';
import { JSDOM } from 'jsdom';
import { sanitizeRichText } from '../../assets/svelte/editor/sanitizeHtml.js';

// Bun's built-in `undici` shim omits `interceptors.decompress`, which jsdom >= 31.3.0 requires when constructing a JSDOM instance.
if (undiciInterceptors && typeof undiciInterceptors.decompress !== 'function') {
	undiciInterceptors.decompress = () => (dispatch) => dispatch;
}

const originalWindow = globalThis.window;

afterEach(() => {
	if (originalWindow === undefined) {
		delete globalThis.window;
	} else {
		globalThis.window = originalWindow;
	}
});

test('sanitizeRichText strips all markup fail-closed when DOM window is unavailable', () => {
	delete globalThis.window;
	const dirty = '<p>Hello</p><script>alert(1)</script><p onclick="evil()">World</p>';
	const clean = sanitizeRichText(dirty);
	expect(clean).not.toContain('<script');
	expect(clean).not.toContain('onclick=');
	expect(clean).not.toContain('<p>');
	expect(clean).toContain('Hello');
	expect(clean).toContain('World');
});

test('sanitizeRichText uses real DOMPurify with jsdom to strip XSS and enforce safe attributes', () => {
	const { window } = new JSDOM('', { url: 'https://cms.example.test/' });
	globalThis.window = window;

	const dirty = [
		'<p><strong>Safe</strong> text</p>',
		'<script>alert(1)</script>',
		'<img src="x" onerror="alert(2)">',
		'<a href="javascript:alert(3)" target="_blank">Bad JS</a>',
		'<a href="\\\\evil.com/phish">Backslash</a>',
		'<a href="https://example.com" target="_blank">Good External</a>',
		'<a href="/about" target="_self" lang="fr">Internal</a>',
		'<span lang="en" style="color:red" onclick="x()">Span</span>',
	].join('');

	const clean = sanitizeRichText(dirty);
	expect(clean).toContain('<strong>Safe</strong>');
	expect(clean).not.toContain('<script');
	expect(clean).not.toContain('alert(1)');
	expect(clean).not.toContain('<img');
	expect(clean).not.toContain('onerror');
	expect(clean).not.toContain('javascript:');
	expect(clean).not.toContain('evil.com');
	expect(clean).not.toContain('onclick');
	expect(clean).not.toContain('style=');
	expect(clean).toContain('href="https://example.com"');
	expect(clean).toContain('rel="noopener noreferrer"');
	expect(clean).toContain('<span lang="en">Span</span>');
	expect(clean).not.toContain('<a href="/about" target="_self" lang="fr">');
});
