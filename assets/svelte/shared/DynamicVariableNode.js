/**
 * Dynamic variable token utilities and TipTap atomic inline Node factory.
 *
 * Canonical token format: `{{namespace.key}}` or `{{namespace.key|format}}`.
 * In the editor, tokens render as highlighted atomic inline pills that:
 * - Delete atomically via Backspace / Delete or click-select + Delete
 * - Support mobile touch long-press (~500ms) context menu with Delete / Copy
 * - Copy to clipboard as canonical `{{namespace.key}}` text
 * - Parse back from pasted `{{namespace.key}}` text into inline pills
 */

export const DYNAMIC_VAR_TOKEN_RE = /\{\{([a-z][a-z0-9_.-]{1,120})(?:\|([a-z][a-z0-9_-]{1,32}))?\}\}/g;

/**
 * @param {string} token
 * @param {string|null|undefined} [format]
 * @returns {string}
 */
export function formatTokenString(token, format = null) {
	const cleanToken = String(token ?? '').trim();
	const cleanFormat = typeof format === 'string' ? format.trim() : '';
	if (!cleanToken) return '';
	if (!cleanFormat || cleanFormat === 'plain') {
		return `{{${cleanToken}}}`;
	}
	return `{{${cleanToken}|${cleanFormat}}}`;
}

/**
 * @param {string} raw
 * @returns {boolean}
 */
export function containsDynamicVariableToken(raw) {
	if (typeof raw !== 'string' || !raw.includes('{{')) return false;
	DYNAMIC_VAR_TOKEN_RE.lastIndex = 0;
	return DYNAMIC_VAR_TOKEN_RE.test(raw);
}

/**
 * @param {string} str
 * @returns {string}
 */
function escapeAttr(str) {
	return String(str)
		.replace(/&/g, '&amp;')
		.replace(/"/g, '&quot;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;');
}

/**
 * @param {string} str
 * @returns {string}
 */
function escapeHtml(str) {
	return String(str)
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;');
}

/**
 * Convert canonical `{{token}}` / `{{token|format}}` occurrences in an HTML or
 * plain-text string into `<span data-dynamic-var="...">` chip markup for TipTap.
 *
 * @param {string} input
 * @param {Array<{fullKey?:string, label?:string}>} [catalog]
 * @param {boolean} [escapePlainText]
 * @returns {string}
 */
export function tokensToHtml(input, catalog = [], escapePlainText = false) {
	const text = typeof input === 'string' ? input : '';
	if (!text) return '';
	const labelMap = new Map();
	for (const item of catalog ?? []) {
		if (item && typeof item.fullKey === 'string' && typeof item.label === 'string') {
			labelMap.set(item.fullKey, item.label);
		}
	}

	const source = escapePlainText ? escapeHtml(text) : text;
	DYNAMIC_VAR_TOKEN_RE.lastIndex = 0;
	return source.replace(DYNAMIC_VAR_TOKEN_RE, (_match, fullKey, format) => {
		const fmt = format && format !== 'plain' ? format : '';
		const label = labelMap.get(fullKey) ?? fullKey;
		const display = fmt ? `${label} (${fmt})` : label;
		const fmtAttr = fmt ? ` data-dynamic-var-format="${escapeAttr(fmt)}"` : '';
		return `<span class="iikiti-var-chip" data-dynamic-var="${escapeAttr(fullKey)}"${fmtAttr} data-dynamic-var-label="${escapeAttr(label)}" contenteditable="false">${escapeHtml(display)}</span>`;
	});
}

/**
 * Convert `<span ... data-dynamic-var="...">...</span>` chip markup back into
 * canonical `{{token}}` / `{{token|format}}` strings for clean storage and
 * copy/paste portability.
 *
 * @param {string} html
 * @returns {string}
 */
export function htmlToTokens(html) {
	if (typeof html !== 'string' || !html.includes('data-dynamic-var')) {
		return typeof html === 'string' ? html : '';
	}
	return html.replace(
		/<span\b([^>]*\bdata-dynamic-var="([^"]+)"[^>]*)>[\s\S]*?<\/span>/gi,
		(_match, attrs, token) => {
			const fmtMatch = /\bdata-dynamic-var-format="([^"]+)"/i.exec(attrs);
			const format = fmtMatch ? fmtMatch[1] : null;
			return formatTokenString(token, format);
		},
	);
}

/**
 * Factory creating the TipTap `DynamicVariable` atomic inline Node using the
 * dynamically imported `@tiptap/core` `Node` class.
 *
 * @param {any} NodeClass
 * @param {Array<{fullKey?:string, label?:string}>} [catalog]
 */
export function createDynamicVariableNode(NodeClass, catalog = []) {
	const labelMap = new Map();
	for (const item of catalog ?? []) {
		if (item && typeof item.fullKey === 'string' && typeof item.label === 'string') {
			labelMap.set(item.fullKey, item.label);
		}
	}

	return NodeClass.create({
		name: 'dynamicVariable',
		group: 'inline',
		inline: true,
		atom: true,
		selectable: true,
		draggable: false,

		addAttributes() {
			return {
				token: {
					default: '',
					parseHTML: (el) => el.getAttribute('data-dynamic-var') ?? '',
				},
				format: {
					default: '',
					parseHTML: (el) => el.getAttribute('data-dynamic-var-format') ?? '',
				},
				label: {
					default: '',
					parseHTML: (el) => el.getAttribute('data-dynamic-var-label') ?? '',
				},
			};
		},

		parseHTML() {
			return [{ tag: 'span[data-dynamic-var]' }];
		},

		renderHTML({ node }) {
			const token = String(node.attrs.token ?? '');
			const format = String(node.attrs.format ?? '');
			const label = String(node.attrs.label || labelMap.get(token) || token);
			const display = format && format !== 'plain' ? `${label} (${format})` : label;
			const attrs = {
				class: 'iikiti-var-chip',
				'data-dynamic-var': token,
				'data-dynamic-var-label': label,
				contenteditable: 'false',
			};
			if (format && format !== 'plain') {
				attrs['data-dynamic-var-format'] = format;
			}
			return ['span', attrs, display];
		},

		renderText({ node }) {
			return formatTokenString(node.attrs.token, node.attrs.format);
		},

		addNodeView() {
			return ({ node, editor, getPos }) => {
				const dom = document.createElement('span');
				const token = String(node.attrs.token ?? '');
				const format = String(node.attrs.format ?? '');
				const label = String(node.attrs.label || labelMap.get(token) || token);
				const display = format && format !== 'plain' ? `${label} (${format})` : label;

				dom.className = 'iikiti-var-chip';
				dom.setAttribute('data-dynamic-var', token);
				dom.setAttribute('data-dynamic-var-label', label);
				if (format && format !== 'plain') {
					dom.setAttribute('data-dynamic-var-format', format);
				}
				dom.setAttribute('contenteditable', 'false');
				dom.setAttribute('role', 'button');
				dom.setAttribute('tabindex', '-1');
				dom.setAttribute('title', formatTokenString(token, format));
				dom.textContent = display;

				let longPressTimer = null;
				const clearLongPress = () => {
					if (longPressTimer !== null) {
						window.clearTimeout(longPressTimer);
						longPressTimer = null;
					}
				};

				const showContextMenu = (x, y) => {
					const existing = document.querySelector('.iikiti-var-chip-menu');
					if (existing) existing.remove();

					const menu = document.createElement('div');
					menu.className = 'iikiti-var-chip-menu';
					menu.setAttribute('role', 'menu');
					menu.style.left = `${Math.max(8, Math.min(x, window.innerWidth - 180))}px`;
					menu.style.top = `${Math.max(8, Math.min(y, window.innerHeight - 100))}px`;

					const copyBtn = document.createElement('button');
					copyBtn.type = 'button';
					copyBtn.className = 'iikiti-var-chip-menu__item';
					copyBtn.textContent = 'Copy token';
					const close = (ev) => {
						if (!menu.contains(ev.target)) {
							cleanupMenu();
						}
					};
					const cleanupMenu = () => {
						menu.remove();
						document.removeEventListener('pointerdown', close, true);
					};

					copyBtn.addEventListener('click', () => {
						void navigator.clipboard?.writeText(formatTokenString(token, format));
						cleanupMenu();
					});

					const deleteBtn = document.createElement('button');
					deleteBtn.type = 'button';
					deleteBtn.className = 'iikiti-var-chip-menu__item iikiti-var-chip-menu__item--danger';
					deleteBtn.textContent = 'Delete';
					deleteBtn.addEventListener('click', () => {
						const pos = typeof getPos === 'function' ? getPos() : null;
						if (typeof pos === 'number' && editor.isEditable) {
							editor.chain().focus().deleteRange({ from: pos, to: pos + node.nodeSize }).run();
						}
						cleanupMenu();
					});

					menu.append(copyBtn, deleteBtn);
					document.body.appendChild(menu);
					document.addEventListener('pointerdown', close, true);
				};

				dom.addEventListener('touchstart', (ev) => {
					if (!editor.isEditable) return;
					const touch = ev.touches?.[0];
					if (!touch) return;
					clearLongPress();
					longPressTimer = window.setTimeout(() => {
						showContextMenu(touch.clientX, touch.clientY);
					}, 500);
				}, { passive: true });
				dom.addEventListener('touchend', clearLongPress, { passive: true });
				dom.addEventListener('touchmove', clearLongPress, { passive: true });
				dom.addEventListener('contextmenu', (ev) => {
					if (!editor.isEditable) return;
					ev.preventDefault();
					showContextMenu(ev.clientX, ev.clientY);
				});

				return {
					dom,
					destroy() {
						clearLongPress();
					},
				};
			};
		},
	});
}
