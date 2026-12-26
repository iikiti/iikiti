import { describe, expect, it, mock } from 'bun:test';
import { hydrateRelatedContent } from '../../plugins/iikiti-related-content/assets/frontend/related-content.js';

describe('hydrateRelatedContent', () => {
	it('forwards types, showImages, limit clamping, and prevents double hydration', () => {
		const load = mock(() => {});
		(globalThis as any).window = { iikiti: { fragments: { load } } };

		const node = {
			dataset: {
				objectId: '42',
				kind: 'goes_with',
				limit: '99',
				layout: 'list',
				title: 'Accessories',
				types: 'product, Page',
				showImages: 'false',
			} as Record<string, string>,
		};
		const root = { querySelectorAll: () => [node] };

		expect(hydrateRelatedContent(root as any)).toBe(1);
		expect(hydrateRelatedContent(root as any)).toBe(0);
		expect(load).toHaveBeenCalledTimes(1);
		expect(load).toHaveBeenCalledWith(
			'iikiti-related-content.block',
			{
				objectId: 42,
				kind: 'goes_with',
				limit: 24,
				layout: 'list',
				title: 'Accessories',
				types: ['product', 'page'],
				showImages: false,
			},
			node,
		);
	});

	it('skips invalid objectId and returns 0 when fragment loader is absent', () => {
		const load = mock(() => {});
		(globalThis as any).window = { iikiti: { fragments: { load } } };
		const root = {
			querySelectorAll: () => [
				{ dataset: { objectId: '0' } },
				{ dataset: { objectId: '-5' } },
				{ dataset: { objectId: 'abc' } },
			],
		};
		expect(hydrateRelatedContent(root as any)).toBe(0);
		expect(load).toHaveBeenCalledTimes(0);

		(globalThis as any).window = {};
		expect(hydrateRelatedContent({ querySelectorAll: () => [{ dataset: { objectId: '1' } }] } as any)).toBe(0);
	});

	it('truncates title to 120 chars and parses showImages="0"', () => {
		const load = mock(() => {});
		(globalThis as any).window = { iikiti: { fragments: { load } } };
		const node = {
			dataset: {
				objectId: '7',
				title: 'x'.repeat(200),
				showImages: '0',
			} as Record<string, string>,
		};
		expect(hydrateRelatedContent({ querySelectorAll: () => [node] } as any)).toBe(1);
		expect(load).toHaveBeenCalledWith(
			'iikiti-related-content.block',
			{
				objectId: 7,
				kind: 'related',
				limit: 6,
				layout: 'grid',
				title: 'x'.repeat(120),
				showImages: false,
			},
			node,
		);
	});
});
