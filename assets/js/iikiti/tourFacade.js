/**
 * Lightweight synchronous facade for `window.iikiti.tour` that keeps `tour.js`
 * out of the critical `iikiti` entry bundle until a tour is actually started.
 *
 * @param {() => Promise<typeof import('./tour.js')>} [importImplementation]
 */
export function createTourFacade(importImplementation = () => import('./tour.js')) {
	/** @type {typeof import('./tour.js') | null} */
	let impl = null;
	/** @type {Promise<typeof import('./tour.js')> | null} */
	let loadingPromise = null;

	/** @type {Array<any>} */
	const pendingTours = [];
	/** @type {Array<[string, Function]>} */
	const pendingActions = [];
	/** @type {Array<{ fn: Function, active: boolean, unsub: Function | null }>} */
	const pendingListeners = [];

	function load() {
		if (impl) {
			return Promise.resolve(impl);
		}
		if (!loadingPromise) {
			loadingPromise = importImplementation()
				.then((mod) => {
					impl = mod;
					if (typeof mod.installTour === 'function') {
						mod.installTour();
					}
					for (const [name, fn] of pendingActions.splice(0)) {
						mod.registerAction(name, fn);
					}
					for (const def of pendingTours.splice(0)) {
						mod.register(def);
					}
					for (const entry of pendingListeners.splice(0)) {
						if (entry.active) {
							entry.unsub = mod.on(entry.fn);
						}
					}
					if (typeof window !== 'undefined') {
						const w = /** @type {any} */ (window);
						w.iikiti = w.iikiti ?? {};
						w.iikiti.tour = facade;
					}
					return mod;
				})
				.catch((error) => {
					loadingPromise = null;
					throw error;
				});
		}
		return loadingPromise;
	}

	const facade = {
		/** @param {any} def */
		register(def) {
			if (impl) {
				impl.register(def);
				return;
			}
			if (def && def.id && Array.isArray(def.steps)) {
				const existingIndex = pendingTours.findIndex((t) => t.id === def.id);
				if (existingIndex >= 0) {
					pendingTours[existingIndex] = def;
				} else {
					pendingTours.push(def);
				}
			}
		},
		list() {
			return impl ? impl.list() : pendingTours.slice();
		},
		/**
		 * @param {string} id
		 * @param {number} [stepIndex]
		 */
		start(id, stepIndex = 0) {
			if (impl) {
				impl.start(id, stepIndex);
				return;
			}
			void load().then((mod) => mod.start(id, stepIndex));
		},
		next() {
			if (impl) impl.next();
		},
		prev() {
			if (impl) impl.prev();
		},
		/** @param {number} index */
		jumpTo(index) {
			if (impl) impl.jumpTo(index);
		},
		end() {
			if (impl) impl.end();
		},
		/** @param {Function} fn */
		on(fn) {
			if (impl) {
				return impl.on(fn);
			}
			const entry = { fn, active: true, unsub: /** @type {Function | null} */ (null) };
			pendingListeners.push(entry);
			return () => {
				entry.active = false;
				if (entry.unsub) {
					entry.unsub();
					entry.unsub = null;
				} else {
					const idx = pendingListeners.indexOf(entry);
					if (idx >= 0) pendingListeners.splice(idx, 1);
				}
			};
		},
		getState() {
			return impl ? impl.getState() : null;
		},
		/**
		 * @param {string} name
		 * @param {Function} fn
		 */
		registerAction(name, fn) {
			if (impl) {
				impl.registerAction(name, fn);
				return;
			}
			pendingActions.push([name, fn]);
		},
		/**
		 * @param {any} target
		 * @param {boolean} [onState]
		 */
		highlight(target, onState = true) {
			if (impl) {
				impl.highlight(target, onState);
			}
		},
		/** @param {any} target */
		resolveTarget(target) {
			return impl ? impl.resolveTarget(target) : null;
		},
	};

	return facade;
}

/**
 * Install the lazy tour facade on `window.iikiti.tour`.
 * @param {() => Promise<typeof import('./tour.js')>} [importImplementation]
 */
export function installTourFacade(importImplementation = () => import('./tour.js')) {
	const facade = createTourFacade(importImplementation);
	if (typeof window !== 'undefined') {
		const w = /** @type {any} */ (window);
		w.iikiti = w.iikiti ?? {};
		w.iikiti.tour = facade;
	}
	return facade;
}
