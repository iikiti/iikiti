import { describe, expect, test } from 'bun:test';
import { collectFormPayload } from '../../plugins/iikiti-forms/assets/frontend/payment';

describe('iikiti-forms advanced frontend helpers', () => {
	test('collectFormPayload preserves multi-value keys and strips internal _ fields', () => {
		const fakeEntries: Array<[string, string]> = [
			['name', 'Ada'],
			['_iikiti_form_token', 'secret-token'],
			['topics[]', 'news'],
			['topics[]', 'events'],
			['tag', 'a'],
			['tag', 'b'],
		];
		const originalFormData = globalThis.FormData;
		globalThis.FormData = class {
			forEach(cb: (value: string, key: string) => void): void {
				for (const [k, v] of fakeEntries) cb(v, k);
			}
		} as unknown as typeof FormData;

		try {
			const payload = collectFormPayload({} as HTMLFormElement);
			expect(payload).toEqual({
				name: 'Ada',
				topics: ['news', 'events'],
				tag: ['a', 'b'],
			});
		} finally {
			globalThis.FormData = originalFormData;
		}
	});
});
