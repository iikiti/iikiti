import { test, expect } from 'bun:test';
import { createTourFacade } from '../../assets/js/iikiti/tourFacade.js';

function createMockTourModule() {
	const calls = [];
	const tours = new Map();
	const actions = new Map();
	const listeners = new Set();
	let active = null;

	return {
		calls,
		tours,
		actions,
		listeners,
		installTour() {
			calls.push('installTour');
		},
		register(def) {
			calls.push(['register', def.id]);
			tours.set(def.id, def);
		},
		list() {
			return Array.from(tours.values());
		},
		start(id, stepIndex = 0) {
			calls.push(['start', id, stepIndex]);
			active = { tourId: id, stepIndex, total: tours.get(id)?.steps?.length ?? 0 };
			for (const fn of listeners) fn(active);
		},
		next() {
			calls.push('next');
		},
		prev() {
			calls.push('prev');
		},
		jumpTo(index) {
			calls.push(['jumpTo', index]);
		},
		end() {
			calls.push('end');
			active = null;
		},
		on(fn) {
			listeners.add(fn);
			return () => listeners.delete(fn);
		},
		getState() {
			return active;
		},
		registerAction(name, fn) {
			calls.push(['registerAction', name]);
			actions.set(name, fn);
		},
		highlight(target, onState) {
			calls.push(['highlight', target, onState]);
		},
		resolveTarget(target) {
			return target ? { target } : null;
		},
	};
}

test('does not import tour.js until start() is called and buffers sync API calls', async () => {
	let imports = 0;
	const mod = createMockTourModule();
	const facade = createTourFacade(async () => {
		imports += 1;
		return mod;
	});

	const seen = [];
	const unsubRemoved = facade.on(() => seen.push('removed'));
	unsubRemoved();
	facade.on((state) => seen.push(state.tourId));
	facade.registerAction('custom', () => {});
	facade.register({ id: 'intro', name: 'Intro', steps: [{ target: '#a' }] });
	facade.register({ name: 'invalid' });

	expect(imports).toBe(0);
	expect(facade.list().map((t) => t.id)).toEqual(['intro']);
	expect(facade.getState()).toBeNull();
	expect(facade.resolveTarget('#a')).toBeNull();

	facade.start('intro', 1);
	await new Promise((resolve) => setTimeout(resolve, 0));

	expect(imports).toBe(1);
	expect(mod.actions.has('custom')).toBe(true);
	expect(seen).toEqual(['intro']);
	expect(facade.getState()).toEqual({ tourId: 'intro', stepIndex: 1, total: 1 });
	expect(facade.resolveTarget('#a')).toEqual({ target: '#a' });

	facade.next();
	facade.prev();
	facade.jumpTo(0);
	facade.highlight('#a', false);
	facade.end();
	expect(mod.calls).toContain('next');
	expect(mod.calls).toContain('prev');
	expect(mod.calls).toContain('end');
});
