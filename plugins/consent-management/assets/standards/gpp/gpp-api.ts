export interface GppRuntimeState {
	gppVersion: string;
	cmpStatus: 'stub' | 'loading' | 'loaded' | 'error';
	cmpDisplayStatus: 'hidden' | 'visible' | 'disabled';
	signalStatus: 'not ready' | 'ready';
	supportedAPIs: string[];
	cmpId: number;
	sectionList: number[];
	applicableSections: number[];
	gppString: string;
	parsedSections: Record<string, unknown>;
}

type GppCallback = (data: unknown, success: boolean) => void;

export function installGppApi(targetWindow: Record<string, unknown>, initialState: Partial<GppRuntimeState> = {}) {
	let listenerSeq = 1;
	const listeners = new Map<number, GppCallback>();

	const state: GppRuntimeState = {
		gppVersion: '1.1',
		cmpStatus: 'loaded',
		cmpDisplayStatus: 'hidden',
		signalStatus: 'not ready',
		supportedAPIs: ['2:tcfeuv2', '7:usnat', '8:usca', '9:usva', '10:usco', '11:usut', '12:usct'],
		cmpId: initialState.cmpId ?? 0,
		sectionList: initialState.sectionList ?? [],
		applicableSections: initialState.applicableSections ?? [-1],
		gppString: initialState.gppString ?? '',
		parsedSections: initialState.parsedSections ?? {},
	};

	function emit(eventName: string, data: unknown) {
		for (const [listenerId, cb] of listeners.entries()) {
			try {
				cb({ eventName, listenerId, data, pingData: { ...state } }, true);
			} catch {
				// isolate listener errors
			}
		}
	}

	const gppFn = (command: string, callback?: GppCallback, parameter?: unknown) => {
		const cb = typeof callback === 'function' ? callback : () => {};
		switch (command) {
			case 'ping':
				cb({ ...state }, true);
				return;
			case 'getGPPData':
				cb({ gppString: state.gppString, applicableSections: state.applicableSections, parsedSections: state.parsedSections }, true);
				return;
			case 'hasSection':
				cb(typeof parameter === 'string' && Object.prototype.hasOwnProperty.call(state.parsedSections, parameter), true);
				return;
			case 'getSection':
				cb(typeof parameter === 'string' ? (state.parsedSections[parameter] ?? null) : null, true);
				return;
			case 'getField': {
				if (typeof parameter !== 'string' || !parameter.includes('.')) {
					cb(null, false);
					return;
				}
				const [sec, field] = parameter.split('.', 2);
				const obj = state.parsedSections[sec] as Record<string, unknown> | undefined;
				cb(obj ? (obj[field] ?? null) : null, true);
				return;
			}
			case 'addEventListener': {
				const id = listenerSeq++;
				listeners.set(id, cb);
				cb({ eventName: 'listenerRegistered', listenerId: id, data: true, pingData: { ...state } }, true);
				return;
			}
			case 'removeEventListener': {
				const removed = typeof parameter === 'number' && listeners.delete(parameter);
				cb(removed, removed);
				return;
			}
			default:
				cb(null, false);
		}
	};

	// Drain any queued stub calls
	const existing = targetWindow.__gpp as { queue?: Array<[string, GppCallback?, unknown?]> } | undefined;
	const queued = Array.isArray(existing?.queue) ? existing.queue : [];
	targetWindow.__gpp = gppFn;
	for (const args of queued) {
		gppFn(args[0], args[1], args[2]);
	}

	return {
		update(next: Partial<GppRuntimeState>) {
			const prevString = state.gppString;
			Object.assign(state, next);
			if (next.gppString !== undefined && next.gppString !== prevString) {
				emit('sectionChange', state.gppString);
			}
			if (next.signalStatus === 'ready') {
				emit('signalStatus', 'ready');
			}
		},
		getState: () => ({ ...state }),
	};
}
