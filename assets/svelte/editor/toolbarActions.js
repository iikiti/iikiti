/**
 * Toolbar action registry for the front-end block editor.
 *
 * Plugins register top-bar buttons via `window.iikiti.editor.toolbar` so they
 * appear in `Toolbar.svelte` without modifying core chrome.
 */

import { writable } from 'svelte/store';
import { markReady } from '../../js/iikiti/ready.js';

/** @type {Array<{ action: ToolbarAction, seq: number }>} */
const actions = [];
let actionSeq = 0;

/** Reactive counter bumped whenever actions are registered/unregistered. */
export const toolbarActionsVersion = writable(0);

function bump() {
	toolbarActionsVersion.update((v) => v + 1);
}

/**
 * @typedef {object} ToolbarAction
 * @property {string} id
 * @property {string} label
 * @property {string} [icon]
 * @property {number} [order]
 * @property {boolean} [allowReadOnly]
 * @property {(ctx: Record<string, unknown>) => boolean} [applies]
 * @property {(ctx: Record<string, unknown>) => void | Promise<void>} run
 */

/**
 * Register (or replace) a toolbar action by id.
 *
 * @param {ToolbarAction} action
 * @returns {void}
 */
export function registerToolbarAction(action) {
	if (!action?.id || typeof action.run !== 'function') return;
	const idx = actions.findIndex((entry) => entry.action.id === action.id);
	const entry = { action, seq: ++actionSeq };
	if (idx >= 0) actions[idx] = entry;
	else actions.push(entry);
	bump();
}

/**
 * Remove a previously registered toolbar action.
 *
 * @param {string} id
 */
export function unregisterToolbarAction(id) {
	const idx = actions.findIndex((entry) => entry.action.id === id);
	if (idx >= 0) {
		actions.splice(idx, 1);
		bump();
	}
}

/**
 * Resolve all applicable toolbar actions sorted by ascending `order`.
 *
 * @param {Record<string, unknown>} [ctx]
 * @returns {ToolbarAction[]}
 */
export function getToolbarActions(ctx = {}) {
	return actions
		.filter(({ action }) => {
			if (!action.applies) return true;
			try {
				return Boolean(action.applies(ctx));
			} catch {
				return false;
			}
		})
		.sort((a, b) => (Number(a.action.order ?? 50) - Number(b.action.order ?? 50)) || (a.seq - b.seq))
		.map(({ action }) => action);
}

/**
 * Execute a toolbar action safely inside try/catch.
 *
 * @param {ToolbarAction} action
 * @param {Record<string, unknown>} [ctx]
 */
export function runToolbarAction(action, ctx = {}) {
	if (!action || typeof action.run !== 'function') return;
	try {
		const res = action.run(ctx);
		if (res && typeof res.catch === 'function') {
			res.catch(() => {});
		}
	} catch {
		/* a broken plugin toolbar action must not break the editor */
	}
}

/**
 * Expose the registry on `window.iikiti.editor.toolbar` for plugin UI bundles.
 */
export function installToolbarApi() {
	if (typeof window === 'undefined') return;
	const w = /** @type {any} */ (window);
	w.iikiti = w.iikiti || {};
	w.iikiti.editor = w.iikiti.editor || {};
	w.iikiti.editor.toolbar = {
		register: registerToolbarAction,
		unregister: unregisterToolbarAction,
		getAll: getToolbarActions,
	};
	markReady('editor.toolbar');
}
