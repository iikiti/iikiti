type TcfCallback = (tcData: unknown, success: boolean) => void;

export interface TcfShimState {
	tcString: string;
	cmpId: number;
	cmpVersion: number;
	gdprApplies: boolean;
	eventStatus: 'tcloaded' | 'cmpuishown' | 'useractioncomplete';
}

export function installTcfShim(targetWindow: Record<string, unknown>, initial: Partial<TcfShimState> = {}) {
	let seq = 1;
	const listeners = new Map<number, TcfCallback>();
	const state: TcfShimState = {
		tcString: initial.tcString ?? '',
		cmpId: initial.cmpId ?? 0,
		cmpVersion: initial.cmpVersion ?? 1,
		gdprApplies: initial.gdprApplies ?? false,
		eventStatus: initial.eventStatus ?? 'tcloaded',
	};

	function buildTcData(listenerId?: number) {
		return {
			tcString: state.tcString,
			tcfPolicyVersion: 4,
			cmpId: state.cmpId,
			cmpVersion: state.cmpVersion,
			gdprApplies: state.gdprApplies,
			eventStatus: state.eventStatus,
			cmpStatus: 'loaded',
			isServiceSpecific: true,
			...(listenerId !== undefined ? { listenerId } : {}),
		};
	}

	const tcfFn = (command: string, _version: number, callback?: TcfCallback, parameter?: unknown) => {
		const cb = typeof callback === 'function' ? callback : () => {};
		switch (command) {
			case 'ping':
				cb({ gdprApplies: state.gdprApplies, cmpLoaded: true, cmpStatus: 'loaded', apiVersion: '2.2', cmpId: state.cmpId, cmpVersion: state.cmpVersion }, true);
				return;
			case 'getTCData':
				cb(buildTcData(), true);
				return;
			case 'addEventListener': {
				const id = seq++;
				listeners.set(id, cb);
				cb(buildTcData(id), true);
				return;
			}
			case 'removeEventListener': {
				const ok = typeof parameter === 'number' && listeners.delete(parameter);
				cb(ok, ok);
				return;
			}
			default:
				cb(null, false);
		}
	};

	targetWindow.__tcfapi = tcfFn;

	return {
		update(next: Partial<TcfShimState>) {
			Object.assign(state, next);
			for (const [id, cb] of listeners.entries()) {
				try {
					cb(buildTcData(id), true);
				} catch {
					// ignore
				}
			}
		},
	};
}
