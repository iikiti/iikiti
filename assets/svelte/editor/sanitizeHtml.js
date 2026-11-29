import DOMPurify from 'dompurify';

const ALLOWED_TAGS = [
	'p',
	'br',
	'strong',
	'b',
	'em',
	'i',
	'u',
	's',
	'code',
	'pre',
	'blockquote',
	'ul',
	'ol',
	'li',
	'h1',
	'h2',
	'h3',
	'h4',
	'h5',
	'h6',
	'a',
	'span',
	'hr',
];

const ALLOWED_ATTR = ['href', 'title', 'target', 'rel', 'lang'];
const ALLOWED_URI_REGEXP = /^(?:(?:https?|mailto):|\/(?:$|[^/\\])|#)/i;

let hooksRegistered = false;

/**
 * Client-side HTML5 rich-text sanitizer mirroring `RichTextSanitizer.php`.
 *
 * @param {unknown} html
 * @returns {string}
 */
export function sanitizeRichText(html) {
	if (typeof html !== 'string' || !html.trim()) {
		return '';
	}

	if (typeof window === 'undefined' || typeof DOMPurify?.sanitize !== 'function') {
		return html
			.replace(/<[^>]*>/g, '')
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	if (!hooksRegistered && typeof DOMPurify.addHook === 'function') {
		hooksRegistered = true;
		DOMPurify.addHook('afterSanitizeAttributes', (node) => {
			if (node.tagName === 'A' && node.getAttribute('target') === '_blank') {
				node.setAttribute('rel', 'noopener noreferrer');
			}
		});
	}

	return String(
		DOMPurify.sanitize(html, {
			ALLOWED_TAGS,
			ALLOWED_ATTR,
			ALLOWED_URI_REGEXP,
			FORBID_TAGS: ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button', 'textarea', 'select'],
		}),
	);
}
