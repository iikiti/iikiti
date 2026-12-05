import { describe, expect, test } from 'bun:test';
import {
	getToolbarActions,
	registerToolbarAction,
	runToolbarAction,
	unregisterToolbarAction,
} from '../../assets/svelte/editor/toolbarActions.js';

describe('toolbarActions', () => {
	test('registers, sorts by order, filters via applies, and unregisters', () => {
		registerToolbarAction({ id: 'b', label: 'B', order: 20, run: () => {} });
		registerToolbarAction({ id: 'a', label: 'A', order: 10, run: () => {} });
		registerToolbarAction({
			id: 'hidden',
			label: 'Hidden',
			order: 5,
			applies: (ctx) => Boolean(ctx.showHidden),
			run: () => {},
		});

		const visible = getToolbarActions({ showHidden: false }).map((a) => a.id);
		expect(visible).toEqual(['a', 'b']);

		const all = getToolbarActions({ showHidden: true }).map((a) => a.id);
		expect(all).toEqual(['hidden', 'a', 'b']);

		unregisterToolbarAction('a');
		unregisterToolbarAction('b');
		unregisterToolbarAction('hidden');
		expect(getToolbarActions()).toEqual([]);
	});

	test('runToolbarAction isolates thrown errors', () => {
		let called = false;
		const action = {
			id: 'err',
			label: 'Err',
			run: () => {
				called = true;
				throw new Error('boom');
			},
		};
		expect(() => runToolbarAction(action, {})).not.toThrow();
		expect(called).toBe(true);
	});
});
