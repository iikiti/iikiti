type UspCallback = (uspData: unknown, success: boolean) => void;

export function installUspShim(targetWindow: Record<string, unknown>, initialUspString = '1---') {
	let uspString = initialUspString;

	targetWindow.__uspapi = (command: string, _version: number, callback?: UspCallback) => {
		const cb = typeof callback === 'function' ? callback : () => {};
		if (command === 'getUSPData') {
			cb({ version: 1, uspString }, true);
			return;
		}
		cb(null, false);
	};

	return {
		update(nextUspString: string) {
			uspString = nextUspString || '1---';
		},
	};
}
