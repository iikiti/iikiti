import { describe, expect, it, beforeEach } from 'bun:test';
import {
	defaultAdminTourSteps,
	registerBlueprintAdminTour,
	startBlueprintAdminTour,
	sanitizeTourStep,
	isTourCompleted,
	markTourCompleted,
} from '../../assets/svelte/admin/lib/blueprintTours';

describe('blueprintTours (admin)', () => {
	let registered: Record<string, any>;
	let startedId: string | null;
	let storage: Record<string, string>;
	let subscribers: Set<(state: any) => void>;

	function emitState(state: any) {
		for (const fn of [...subscribers]) {
			fn(state);
		}
	}

	beforeEach(() => {
		registered = {};
		startedId = null;
		storage = {};
		subscribers = new Set();
		(globalThis as any).window = {
			location: { hash: '' },
			localStorage: {
				getItem: (k: string) => storage[k] ?? null,
				setItem: (k: string, v: string) => {
					storage[k] = v;
				},
			},
			iikiti: {
				tour: {
					register: (def: any) => {
						registered[def.id] = def;
					},
					registerAction: () => {},
					on: (fn: (state: any) => void) => {
						subscribers.add(fn);
						fn(null);
						return () => subscribers.delete(fn);
					},
					start: (id: string) => {
						startedId = id;
						emitState({ tourId: id, stepIndex: 0, total: 1 });
					},
				},
			},
		};
	});

	it('generates default admin tour steps targeting admin.nav.* attributes', () => {
		const steps = defaultAdminTourSteps('Publication & Blog');
		expect(steps.length).toBeGreaterThanOrEqual(4);
		expect(steps.every((s) => s.target.startsWith('admin.nav.'))).toBe(true);
	});

	it('strips html and unknown keys in sanitizeTourStep', () => {
		const sanitized = sanitizeTourStep({
			target: 'admin.nav.sites',
			placement: 'bogus',
			title: 'Sites',
			content: 'Manage sites.',
			html: true,
			before: [{ type: 'evil' }],
		});
		expect(sanitized).toEqual({
			target: 'admin.nav.sites',
			placement: 'bottom',
			title: 'Sites',
			content: 'Manage sites.',
		});
		expect(sanitizeTourStep({ target: '', title: 'Missing' })).toBeNull();
	});

	it('registers, starts, and marks completion via tourApi.on without leaking listeners', () => {
		const tourId = registerBlueprintAdminTour(
			{
				slug: 'blog',
				name: 'Publication & Blog',
				adminTourId: 'blueprint:blog:admin',
			},
			'https://blog.example.com/?tour=blueprint:blog',
		);
		expect(tourId).toBe('blueprint:blog:admin');
		expect(registered[tourId]).toBeDefined();

		startBlueprintAdminTour({
			slug: 'blog',
			name: 'Publication & Blog',
			adminTourId: 'blueprint:blog:admin',
		});
		expect(startedId).toBe('blueprint:blog:admin');
		expect(subscribers.size).toBe(1);
		expect(isTourCompleted(tourId)).toBe(false);

		// Simulate tour end transition.
		emitState(null);
		expect(isTourCompleted(tourId)).toBe(true);
		expect(subscribers.size).toBe(0);
	});

	it('tracks tour completion in localStorage directly', () => {
		expect(isTourCompleted('blueprint:corporate:admin')).toBe(false);
		markTourCompleted('blueprint:corporate:admin');
		expect(isTourCompleted('blueprint:corporate:admin')).toBe(true);
	});
});
