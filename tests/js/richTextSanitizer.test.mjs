import { afterEach, expect, test } from 'bun:test';
import DOMPurify from 'dompurify';
import { sanitizeRichText } from '../../assets/svelte/editor/sanitizeHtml.js';

const originalWindow = globalThis.window;
const originalSanitize = DOMPurify.sanitize;
const originalAddHook = DOMPurify.addHook;

afterEach(() => {
	if (originalWindow === undefined) {
		delete globalThis.window;
	} else {
		globalThis.window = originalWindow;
	}
	DOMPurify.sanitize = originalSanitize;
	DOMPurify.addHook = originalAddHook;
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

test('sanitizeRichText configures DOMPurify ALLOWED_URI_REGEXP and target=_blank hook when window exists', () => {
	globalThis.window = {};
	let capturedConfig = null;
	let capturedHook = null;

	DOMPurify.addHook = (name, fn) => {
		if (name === 'afterSanitizeAttributes') {
			capturedHook = fn;
		}
	};
	DOMPurify.sanitize = (html, config) => {
		capturedConfig = config;
		return html;
	};

	const result = sanitizeRichText('<p><a href="/" target="_blank">Home</a></p>');
	expect(result).toBe('<p><a href="/" target="_blank">Home</a></p>');
	expect(capturedConfig).not.toBeNull();
	expect(capturedConfig.ALLOWED_TAGS).toContain('p');
	expect(capturedConfig.ALLOWED_TAGS).toContain('a');
	expect(capturedConfig.FORBID_TAGS).toContain('script');

	const uriRe = capturedConfig.ALLOWED_URI_REGEXP;
	expect(uriRe.test('/')).toBe(true);
	expect(uriRe.test('/about')).toBe(true);
	expect(uriRe.test('#section')).toBe(true);
	expect(uriRe.test('https://example.com')).toBe(true);
	expect(uriRe.test('mailto:user@example.com')).toBe(true);
	expect(uriRe.test('//evil.com')).toBe(false);
	expect(uriRe.test('/\\evil.com')).toBe(false);
	expect(uriRe.test('javascript:alert(1)')).toBe(false);
	expect(uriRe.test('vbscript:msgbox(1)')).toBe(false);

	if (capturedHook) {
		const attrs = { target: '_blank', rel: '' };
		capturedHook({
			tagName: 'A',
			getAttribute: (k) => attrs[k] ?? null,
			setAttribute: (k, v) => {
				attrs[k] = v;
			},
		});
		expect(attrs.rel).toBe('noopener noreferrer');
	}
});
