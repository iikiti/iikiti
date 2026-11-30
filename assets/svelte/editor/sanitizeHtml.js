import createDOMPurify from 'dompurify';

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
const ALLOWED_URI_REGEXP = /^(?:(?:https?|mailto):|\/(?:$|[^/\\])|#|(?![a-z][a-z0-9+.-]*:|\/\/|\/\\|\\))/i;

let cachedInstance = null;

function getPurifier() {
	if (typeof window === 'undefined') {
		return null;
	}
	if (cachedInstance) {
		return cachedInstance;
	}
	const instance = typeof createDOMPurify === 'function' ? createDOMPurify(window) : createDOMPurify;
	if (!instance || typeof instance.sanitize !== 'function') {
		return null;
	}
	if (typeof instance.addHook === 'function') {
		instance.addHook('afterSanitizeAttributes', (node) => {
			const tag = node.tagName ? node.tagName.toUpperCase() : '';
			if (tag !== 'A') {
				node.removeAttribute('href');
				node.removeAttribute('target');
				node.removeAttribute('rel');
				node.removeAttribute('title');
			} else {
				const target = node.getAttribute('target');
				if (target !== '_blank' && target !== '_self') {
					node.removeAttribute('target');
				}
				if (node.getAttribute('target') === '_blank') {
					node.setAttribute('rel', 'noopener noreferrer');
				} else {
					node.removeAttribute('rel');
				}
			}
			if (tag !== 'SPAN') {
				node.removeAttribute('lang');
			}
		});
	}
	cachedInstance = instance;

	return cachedInstance;
}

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

	const purifier = getPurifier();
	if (!purifier) {
		return html
			.replace(/<[^>]*>/g, '')
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	return String(
		purifier.sanitize(html, {
			ALLOWED_TAGS,
			ALLOWED_ATTR,
			ALLOWED_URI_REGEXP,
			FORBID_TAGS: ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button', 'textarea', 'select'],
		}),
	);
}
