/**
 * Client-side WCAG 2.2 AA block-editor checks:
 * - Heading-level skips & empty headings (1.3.1 / 2.4.6)
 * - Missing DAM alt text & decorative overrides (1.1.1)
 * - Empty interactive elements & generic link text (2.4.4 / 4.1.2)
 * - Form label associations & fieldset legends (1.3.1 / 3.3.2)
 * - Color contrast against active theme CSS custom properties (1.4.3)
 */

import { runColorContrastChecks } from './colorContrastCheck.js';

const FORM_INPUT_TYPES = new Set(['input', 'textarea', 'select', 'range', 'checkbox', 'radio']);
const GENERIC_LINK_TEXT = new Set(['click here', 'here', 'read more', 'more', 'link', 'learn more']);
const FILENAME_ALT_RE = /^(?:img|dsc|screenshot|photo|image|p)?[-_ ]?\d{2,}\.(?:jpe?g|png|gif|webp|avif|svg)$/i;

/**
 * Flatten a region-keyed block tree into document order.
 *
 * @param {Record<string, unknown>} tree
 * @returns {Array<Record<string, any>>}
 */
export function flattenBlockTree(tree) {
	const out = [];
	const walk = (list) => {
		if (!Array.isArray(list)) return;
		for (const node of list) {
			if (!node || typeof node !== 'object') continue;
			out.push(node);
			if (Array.isArray(node.children)) walk(node.children);
		}
	};
	if (tree && typeof tree === 'object') {
		for (const regionNodes of Object.values(tree)) {
			walk(regionNodes);
		}
	}
	return out;
}

/**
 * @param {Record<string, any>} node
 * @returns {string}
 */
function extractHeadingText(node) {
	const direct = typeof node?.content?.text === 'string' ? node.content.text : '';
	if (direct.trim()) return direct.trim();
	if (Array.isArray(node?.children)) {
		return node.children
			.map((c) => (typeof c?.content?.text === 'string' ? c.content.text : ''))
			.join('')
			.trim();
	}
	return '';
}

/**
 * Run all structural + DOM WCAG 2.2 AA checks.
 *
 * @param {Record<string, unknown>} tree
 * @param {ParentNode | null} [rootEl]
 * @param {{ initialHeadingLevel?: number }} [options]
 * @returns {Array<{ code: string, severity: 'error'|'warning', message: string, blockId: string|null, criterion: string }>}
 */
export function runWcagChecks(tree, rootEl = null, options = {}) {
	const findings = [];
	const nodes = flattenBlockTree(tree);
	let lastHeadingLevel = Number.isInteger(options.initialHeadingLevel) ? options.initialHeadingLevel : 1;
	let navCount = 0;

	for (const node of nodes) {
		const blockId = typeof node.id === 'string' ? node.id : null;
		const type = typeof node.type === 'string' ? node.type.toLowerCase() : '';
		const content = node.content && typeof node.content === 'object' ? node.content : {};

		if (type === 'heading') {
			const level = Math.max(1, Math.min(6, Number(content.level ?? 2)));
			const text = extractHeadingText(node);
			if (!text) {
				findings.push({
					code: 'wcag_empty_heading',
					severity: 'error',
					message: `Heading block (H${level}) is empty.`,
					blockId,
					criterion: '2.4.6',
				});
			}
			if (level > lastHeadingLevel + 1) {
				findings.push({
					code: 'wcag_heading_skip',
					severity: 'error',
					message: `Heading level skipped from H${lastHeadingLevel} to H${level}.`,
					blockId,
					criterion: '1.3.1',
				});
			}
			lastHeadingLevel = level;
		} else if (type === 'image') {
			const decorative = Boolean(content.decorative);
			const alt = typeof content.alt === 'string' ? content.alt.trim() : '';
			const defaultAlt = typeof content.source?.defaultAlt === 'string' ? content.source.defaultAlt.trim() : '';
			const effectiveAlt = decorative ? '' : (alt || defaultAlt);

			if (!decorative && !effectiveAlt) {
				findings.push({
					code: 'wcag_missing_alt',
					severity: 'error',
					message: 'Image block is missing alt text (and has no DAM default alt). Mark as decorative if ornamental.',
					blockId,
					criterion: '1.1.1',
				});
			} else if (!decorative && effectiveAlt) {
				if (FILENAME_ALT_RE.test(effectiveAlt)) {
					findings.push({
						code: 'wcag_filename_alt',
						severity: 'warning',
						message: `Image alt text "${effectiveAlt}" looks like a filename.`,
						blockId,
						criterion: '1.1.1',
					});
				} else if (effectiveAlt.length > 150) {
					findings.push({
						code: 'wcag_long_alt',
						severity: 'warning',
						message: 'Image alt text exceeds 150 characters; consider moving detail to a caption.',
						blockId,
						criterion: '1.1.1',
					});
				}
			}

			const link = typeof content.link === 'string' ? content.link.trim() : '';
			const caption = typeof content.caption === 'string' ? content.caption.trim() : '';
			if (link && !effectiveAlt && !caption) {
				findings.push({
					code: 'wcag_empty_linked_image',
					severity: 'error',
					message: 'Linked image has no accessible name (alt text or caption).',
					blockId,
					criterion: '2.4.4',
				});
			}
		} else if (type === 'button') {
			const label = typeof content.text === 'string' ? content.text.trim() : '';
			if (!label) {
				findings.push({
					code: 'wcag_empty_button',
					severity: 'error',
					message: 'Button block has no visible label text.',
					blockId,
					criterion: '4.1.2',
				});
			}
		} else if (FORM_INPUT_TYPES.has(type)) {
			const label = typeof content.label === 'string' ? content.label.trim() : '';
			if (!label) {
				findings.push({
					code: 'wcag_missing_form_label',
					severity: 'error',
					message: `Form ${type} block is missing an associated label.`,
					blockId,
					criterion: '1.3.1',
				});
			}
		} else if (type === 'fieldset') {
			const hasLegend = Array.isArray(node.children) && node.children.some(
				(c) => String(c?.type ?? '').toLowerCase() === 'legend' && typeof c?.content?.text === 'string' && c.content.text.trim() !== '',
			);
			if (!hasLegend) {
				findings.push({
					code: 'wcag_fieldset_missing_legend',
					severity: 'warning',
					message: 'Fieldset block should include a non-empty legend block.',
					blockId,
					criterion: '1.3.1',
				});
			}
		} else if (type === 'navigation') {
			navCount++;
			const ariaLabel = typeof content.ariaLabel === 'string' ? content.ariaLabel.trim() : '';
			if (navCount > 1 && !ariaLabel) {
				findings.push({
					code: 'wcag_nav_missing_label',
					severity: 'warning',
					message: 'Multiple navigation landmarks should have distinct aria-label values.',
					blockId,
					criterion: '1.3.1',
				});
			}
		} else if (type === 'text' && typeof content.content === 'string' && content.content.trim() && typeof DOMParser !== 'undefined') {
			const doc = new DOMParser().parseFromString(`<div>${content.content}</div>`, 'text/html');
			const container = doc.body.firstElementChild;
			if (container) {
				for (const h of container.querySelectorAll('h1, h2, h3, h4, h5, h6')) {
					const level = Number(h.tagName.slice(1));
					if (!h.textContent?.trim()) {
						findings.push({
							code: 'wcag_empty_heading',
							severity: 'error',
							message: `Rich-text heading (H${level}) is empty.`,
							blockId,
							criterion: '2.4.6',
						});
					}
					if (level > lastHeadingLevel + 1) {
						findings.push({
							code: 'wcag_heading_skip',
							severity: 'error',
							message: `Heading level skipped from H${lastHeadingLevel} to H${level} inside text block.`,
							blockId,
							criterion: '1.3.1',
						});
					}
					lastHeadingLevel = level;
				}
				for (const a of container.querySelectorAll('a')) {
					const text = (a.textContent ?? '').trim();
					const aria = `${a.getAttribute('aria-label') ?? ''}${a.getAttribute('aria-labelledby') ?? ''}`.trim();
					const imgAlt = Array.from(a.querySelectorAll('img')).map((i) => i.getAttribute('alt') ?? '').join('').trim();
					if (!text && !aria && !imgAlt) {
						findings.push({
							code: 'wcag_empty_link',
							severity: 'error',
							message: 'Link inside text block has no accessible text.',
							blockId,
							criterion: '2.4.4',
						});
					} else if (text && GENERIC_LINK_TEXT.has(text.toLowerCase())) {
						findings.push({
							code: 'wcag_generic_link',
							severity: 'warning',
							message: `Link text "${text}" is not descriptive out of context.`,
							blockId,
							criterion: '2.4.4',
						});
					}
				}
				for (const img of container.querySelectorAll('img')) {
					if (!img.hasAttribute('alt')) {
						findings.push({
							code: 'wcag_missing_alt',
							severity: 'error',
							message: 'Image inside text block is missing an alt attribute.',
							blockId,
							criterion: '1.1.1',
						});
					}
				}
			}
		}
	}

	if (rootEl) {
		findings.push(...runColorContrastChecks(rootEl));
	}

	return findings;
}
