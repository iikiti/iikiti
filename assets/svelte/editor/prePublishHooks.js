/**
 * Pre-publish hook registry for the front-end block editor.
 *
 * Plugins register async/sync checks via `window.iikiti.editor.prePublish` so
 * they can inspect the live document/DOM and optionally open a checklist modal
 * before `publish()`, `applyPublishingTransition()`, or `schedulePublishing()`
 * sends a request to the server.
 */

import { markReady } from '../../js/iikiti/ready.js';

/**
 * @typedef {object} PrePublishResult
 * @property {'pass'|'warn'|'block'} status
 * @property {string} [summary]
 * @property {boolean} [acknowledgeWarnings]
 */

/**
 * @typedef {object} PrePublishHook
 * @property {string} id
 * @property {number} [order]
 * @property {(ctx: Record<string, unknown>) => boolean} [applies]
 * @property {(ctx: Record<string, unknown>) => PrePublishResult | Promise<PrePublishResult>} run
 */

/** @type {Array<{ hook: PrePublishHook, seq: number }>} */
const hooks = [];
let hookSeq = 0;

/**
 * Register (or replace) a pre-publish hook by id.
 *
 * @param {PrePublishHook} hook
 * @returns {void}
 */
export function registerPrePublishHook(hook) {
	if (!hook?.id || typeof hook.run !== 'function') return;
	const idx = hooks.findIndex((entry) => entry.hook.id === hook.id);
	const entry = { hook, seq: ++hookSeq };
	if (idx >= 0) hooks[idx] = entry;
	else hooks.push(entry);
}

/**
 * Remove a previously registered pre-publish hook.
 *
 * @param {string} id
 */
export function unregisterPrePublishHook(id) {
	const idx = hooks.findIndex((entry) => entry.hook.id === id);
	if (idx >= 0) {
		hooks.splice(idx, 1);
	}
}

/**
 * Execute all applicable pre-publish hooks in ascending `order`.
 * Stops immediately if any hook returns `{ status: 'block' }`.
 *
 * @param {Record<string, unknown>} [ctx]
 * @returns {Promise<{ proceed: boolean, blockedBy?: string, summary?: string }>}
 */
export async function runPrePublishHooks(ctx = {}) {
	const applicable = hooks
		.filter(({ hook }) => {
			if (!hook.applies) return true;
			try {
				return Boolean(hook.applies(ctx));
			} catch {
				return false;
			}
		})
		.sort((a, b) => (Number(a.hook.order ?? 50) - Number(b.hook.order ?? 50)) || (a.seq - b.seq))
		.map(({ hook }) => hook);

	for (const hook of applicable) {
		try {
			const result = await hook.run(ctx);
			if (result && result.status === 'block') {
				return {
					proceed: false,
					blockedBy: hook.id,
					summary: typeof result.summary === 'string' ? result.summary : undefined,
				};
			}
		} catch {
			/* a broken plugin hook must not crash the editor */
		}
	}

	return { proceed: true };
}

/**
 * Expose the registry on `window.iikiti.editor.prePublish` for plugin UI bundles.
 */
export function installPrePublishApi() {
	if (typeof window === 'undefined') return;
	const w = /** @type {any} */ (window);
	w.iikiti = w.iikiti || {};
	w.iikiti.editor = w.iikiti.editor || {};
	w.iikiti.editor.prePublish = {
		register: registerPrePublishHook,
		unregister: unregisterPrePublishHook,
		runAll: runPrePublishHooks,
	};
	markReady('editor.prePublish');
}
