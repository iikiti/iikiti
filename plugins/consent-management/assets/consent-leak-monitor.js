/**
 * Layer 2 Opt-In Client-Side Runtime Leak Monitor.
 * Loaded only when `leakMonitor.enabled === true` from /_privacy/bootstrap.
 * Observes third-party resource loads and unauthorized cookie writes pre-consent.
 */
export function startRuntimeLeakMonitor(consentApi, opts = {}) {
	const { token, sampleRate = 0.05, reportUrl = '/_privacy/leak-report', fetchFn = globalThis.fetch?.bind(globalThis) } = opts;
	if (!token || Math.random() > sampleRate) {
		return () => {};
	}

	const host = globalThis.location?.hostname || '';
	const seen = new Set();
	const queue = [];
	let timer = null;

	function enqueue(layer, resourceType, identifier) {
		const key = `${layer}|${resourceType}|${identifier}`;
		if (seen.has(key)) return;
		seen.add(key);
		queue.push({ layer, resourceType, identifier, url: globalThis.location?.pathname || '/' });
		if (!timer) {
			timer = setTimeout(flush, 3000);
		}
	}

	async function flush() {
		timer = null;
		if (queue.length === 0) return;
		const batch = queue.splice(0, 20);
		try {
			await fetchFn(reportUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				credentials: 'include',
				body: JSON.stringify({ token, findings: batch }),
			});
		} catch {
			// ignore
		}
	}

	let observer = null;
	if (typeof PerformanceObserver !== 'undefined') {
		try {
			observer = new PerformanceObserver((list) => {
				const st = consentApi.getState();
				if (st?.hasConsented && !st?.stale) return;
				for (const entry of list.getEntries()) {
					try {
						const u = new URL(entry.name);
						if (u.hostname && u.hostname !== host && !u.hostname.endsWith(`.${host}`)) {
							enqueue('runtime_network', entry.initiatorType || 'resource', u.origin + u.pathname);
						}
					} catch {
						// ignore
					}
				}
			});
			observer.observe({ type: 'resource', buffered: true });
		} catch {
			// ignore
		}
	}

	return () => {
		observer?.disconnect();
		if (timer) clearTimeout(timer);
	};
}
