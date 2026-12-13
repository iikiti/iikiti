import { describe, expect, test } from 'bun:test';
import { LayoutComponent } from '../../assets/js/iikiti/components/base.js';

describe('LayoutComponent.refresh same-origin guard', () => {
	test('rejects cross-origin data-iikiti-source URLs without calling fetch', async () => {
		const originalWindow = globalThis.window;
		const originalFetch = globalThis.fetch;
		let fetchCalled = false;

		globalThis.window = { location: { href: 'https://example.test/page', origin: 'https://example.test' } };
		globalThis.fetch = async () => {
			fetchCalled = true;
			return new Response('ok');
		};

		try {
			const errors = [];
			const el = { dataset: { iikitiSource: 'https://evil.example/fragment' } };
			const instance = Object.create(LayoutComponent.prototype);
			instance.el = el;
			instance.onError = (e) => errors.push(e);

			const result = await instance.refresh();
			expect(result).toBeNull();
			expect(fetchCalled).toBe(false);
			expect(errors.length).toBe(1);
			expect(String(errors[0]?.message ?? '')).toContain('cross-origin');
		} finally {
			globalThis.window = originalWindow;
			globalThis.fetch = originalFetch;
		}
	});
});
