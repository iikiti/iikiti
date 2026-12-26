/**
 * Lightweight client hydration helper for storefront and event pages that do
 * not render through PageRendering with an `object` context.
 *
 * Usage:
 *   <div data-iikiti-related data-object-id="42" data-kind="goes_with" data-limit="6" data-types="product,page" data-show-images="true"></div>
 */
export function hydrateRelatedContent(root = typeof document !== 'undefined' ? document : null) {
	if (!root || typeof window === 'undefined' || !window.iikiti?.fragments?.load) {
		return 0;
	}
	const nodes = root.querySelectorAll('[data-iikiti-related][data-object-id]');
	let count = 0;
	for (const node of nodes) {
		if (node.dataset.iikitiRelatedLoaded === '1') {
			continue;
		}
		const objectId = Number(node.dataset.objectId || 0);
		if (!Number.isInteger(objectId) || objectId <= 0) {
			continue;
		}
		const params = {
			objectId,
			kind: node.dataset.kind || 'related',
			limit: Math.max(1, Math.min(24, Number(node.dataset.limit || 6) || 6)),
			layout: node.dataset.layout || 'grid',
		};
		if (node.dataset.title) {
			params.title = String(node.dataset.title).slice(0, 120);
		}
		if (node.dataset.types) {
			const types = String(node.dataset.types)
				.split(',')
				.map((t) => t.trim().toLowerCase())
				.filter(Boolean);
			if (types.length > 0) {
				params.types = types;
			}
		}
		if (node.dataset.showImages !== undefined) {
			params.showImages = node.dataset.showImages !== 'false' && node.dataset.showImages !== '0';
		}
		node.dataset.iikitiRelatedLoaded = '1';
		window.iikiti.fragments.load('iikiti-related-content.block', params, node);
		count += 1;
	}
	return count;
}

if (typeof document !== 'undefined') {
	hydrateRelatedContent(document);
}
