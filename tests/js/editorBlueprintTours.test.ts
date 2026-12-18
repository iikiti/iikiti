import { describe, expect, it, beforeEach, afterEach } from 'bun:test';
import {
	buildEditorBlueprintTour,
	registerAndMaybeStartEditorBlueprintTour,
} from '../../assets/svelte/editor/blueprintTours';

describe('blueprintTours (editor)', () => {
	let replacedUrl: string | null;

	beforeEach(() => {
		replacedUrl = null;
		(globalThis as any).window = {
			location: { href: 'https://blog.example.com/?foo=1&tour=blueprint:blog#section' },
			history: {
				replaceState: (_state: any, _title: string, url: string) => {
					replacedUrl = url;
				},
			},
			iikiti: {
				tour: {
					register: () => {},
					start: () => {},
				},
			},
		};
	});

	afterEach(() => {
		delete (globalThis as any).window;
	});

	it('builds tour only for known blueprint slugs (rejects prototype keys & spoofing)', () => {
		const blog = buildEditorBlueprintTour('blog');
		expect(blog?.id).toBe('blueprint:blog:editor');
		expect(blog?.steps.find((s) => s.target === 'toolbar.theme')?.title).toBe('Light & Dark Preview');

		expect(buildEditorBlueprintTour('constructor')).toBeNull();
		expect(buildEditorBlueprintTour('__proto__')).toBeNull();
		expect(buildEditorBlueprintTour('call-helpdesk-now')).toBeNull();
	});

	it('strips tour query param while preserving other params and hash, and returns cancel handle', () => {
		const cancel = registerAndMaybeStartEditorBlueprintTour();
		expect(typeof cancel).toBe('function');
		expect(replacedUrl).toBe('/?foo=1#section');
		cancel?.();
	});

	it('ignores invalid or unknown ?tour values', () => {
		(globalThis as any).window.location.href = 'https://blog.example.com/?tour=blueprint:unknown-slug';
		expect(registerAndMaybeStartEditorBlueprintTour()).toBeNull();
		expect(replacedUrl).toBeNull();
	});
});
