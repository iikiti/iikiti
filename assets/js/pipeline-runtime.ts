/**
 * CSP-Safe, zero-eval Front-End Browser Pipeline Runtime.
 *
 * Executes compiled `frontend` pipeline manifests in topological order with
 * built-in browser triggers, consent-gated storage/analytics, UI actions,
 * and full client-side parity for string/number/array/splitter/combiner/gate/transform nodes.
 */

export interface FrontendPipelineNode {
	id: string;
	key: string;
	kind: 'trigger' | 'action' | 'condition' | 'transform' | 'flow_control';
	config: Record<string, unknown>;
}

export interface FrontendPipelineEdge {
	sourceNodeId: string;
	sourceSocket: string;
	targetNodeId: string;
	targetSocket: string;
}

export interface FrontendPipelineManifest {
	slug: string;
	version: number;
	hash: string;
	triggers: string[];
	nodes: FrontendPipelineNode[];
	edges: FrontendPipelineEdge[];
}

export interface NodeExecutionResult {
	status: 'continue' | 'stop_silently' | 'throw_error';
	outputs?: Record<string, unknown>;
	activeBranches?: string[];
	errorCode?: string;
	errorMessage?: string;
}

export type FrontendActionHandler = (
	node: FrontendPipelineNode,
	inputs: Record<string, unknown>,
) => Promise<NodeExecutionResult> | NodeExecutionResult;

export interface RuntimeOptions {
	hasConsent?: (category: string) => boolean;
	onToast?: (message: string, level: string) => void;
	onModal?: (modalId: string, payload: Record<string, unknown>) => void;
	onAnalytics?: (eventName: string, payload: Record<string, unknown>) => void;
	onError?: (slug: string, errorCode: string, errorMessage: string) => void;
	fetchImpl?: typeof fetch;
	csrfToken?: string;
	allowedRedirectHosts?: string[];
	actionHandlers?: Record<string, FrontendActionHandler>;
}

const MAX_SPLIT_ITEMS = 100;
const MAX_NODE_EXECUTIONS = 500;
const STORAGE_PREFIX = 'iikiti_pipeline:';
const BLOCKED_KEYS = new Set(['__proto__', 'constructor', 'prototype']);
const ESSENTIAL_CONSENT_CATEGORIES = new Set(['necessary', 'essential', 'strictly_necessary']);

function resolvePath(data: Record<string, unknown>, path: string): unknown {
	let current: unknown = data;
	for (const seg of path.split('.')) {
		if (BLOCKED_KEYS.has(seg)) {
			return undefined;
		}
		if (current === null || typeof current !== 'object' || !Object.hasOwn(current as object, seg)) {
			return undefined;
		}
		current = (current as Record<string, unknown>)[seg];
	}
	return current;
}

function toNumeric(v: unknown): number | null {
	if (typeof v === 'number' && Number.isFinite(v)) return v;
	if (typeof v === 'string' && v.trim() !== '' && Number.isFinite(Number(v))) return Number(v);
	return null;
}

export function evaluateCondition(rule: Record<string, unknown>, data: Record<string, unknown>): boolean {
	if (Array.isArray(rule.and)) {
		return rule.and.every((sub) => typeof sub === 'object' && sub !== null && evaluateCondition(sub as Record<string, unknown>, data));
	}
	if (Array.isArray(rule.or)) {
		return rule.or.some((sub) => typeof sub === 'object' && sub !== null && evaluateCondition(sub as Record<string, unknown>, data));
	}
	if (typeof rule.not === 'object' && rule.not !== null) {
		return !evaluateCondition(rule.not as Record<string, unknown>, data);
	}

	const field = typeof rule.field === 'string' ? rule.field : '';
	const op = typeof rule.operator === 'string' ? rule.operator : typeof rule.op === 'string' ? rule.op : 'equals';
	const expected = rule.value;
	const actual = field ? resolvePath(data, field) : data.value;

	switch (op) {
		case 'equals':
		case 'eq':
		case 'strict_equals':
			return actual === expected;
		case 'not_equals':
		case 'neq':
			return actual !== expected;
		case 'gt': {
			const a = toNumeric(actual);
			const b = toNumeric(expected);
			return a !== null && b !== null && a > b;
		}
		case 'gte': {
			const a = toNumeric(actual);
			const b = toNumeric(expected);
			return a !== null && b !== null && a >= b;
		}
		case 'lt': {
			const a = toNumeric(actual);
			const b = toNumeric(expected);
			return a !== null && b !== null && a < b;
		}
		case 'lte': {
			const a = toNumeric(actual);
			const b = toNumeric(expected);
			return a !== null && b !== null && a <= b;
		}
		case 'contains':
			return typeof actual === 'string' && typeof expected === 'string' && actual.includes(expected);
		case 'not_contains':
			return typeof actual === 'string' && typeof expected === 'string' && !actual.includes(expected);
		case 'in':
			return Array.isArray(expected) && expected.includes(actual);
		case 'not_in':
			return Array.isArray(expected) && !expected.includes(actual);
		case 'is_empty':
			return actual === null || actual === undefined || actual === '' || (Array.isArray(actual) && actual.length === 0);
		case 'is_not_empty':
			return !(actual === null || actual === undefined || actual === '' || (Array.isArray(actual) && actual.length === 0));
		case 'regex': {
			if (typeof actual !== 'string' || typeof expected !== 'string' || expected.length === 0 || expected.length > 256) {
				return false;
			}
			try {
				return new RegExp(expected, 'u').test(actual);
			} catch {
				return false;
			}
		}
		default:
			return false;
	}
}

export function isSafeRedirectUrl(url: string, allowedHosts: string[] = []): boolean {
	if (!url || /[\x00-\x20\x7F\\]/.test(url)) {
		return false;
	}
	if (url.startsWith('/')) {
		if (url.startsWith('//')) {
			return false;
		}
		try {
			const base = typeof window !== 'undefined' && window.location?.origin && window.location.origin !== 'null'
				? window.location.origin
				: 'https://example.invalid';
			const parsed = new URL(url, base);
			return parsed.origin === base;
		} catch {
			return false;
		}
	}
	try {
		const parsed = new URL(url);
		if (parsed.protocol !== 'https:') {
			return false;
		}
		if (typeof window !== 'undefined' && window.location?.origin && parsed.origin === window.location.origin) {
			return true;
		}
		const lowerAllowed = allowedHosts.map((h) => h.toLowerCase());
		return lowerAllowed.includes(parsed.hostname.toLowerCase());
	} catch {
		return false;
	}
}

export class FrontendPipelineRuntime {
	private pipelines: FrontendPipelineManifest[] = [];
	private options: RuntimeOptions;
	private firstInteractionFired = false;
	private actionHandlers = new Map<string, FrontendActionHandler>();
	private firedTriggerNodes = new Set<string>();

	constructor(options: RuntimeOptions = {}) {
		this.options = options;
		if (options.actionHandlers) {
			for (const [key, handler] of Object.entries(options.actionHandlers)) {
				this.actionHandlers.set(key, handler);
			}
		}
	}

	registerActionHandler(key: string, handler: FrontendActionHandler): void {
		this.actionHandlers.set(key, handler);
	}

	unregisterActionHandler(key: string): void {
		this.actionHandlers.delete(key);
	}

	loadManifest(pipelines: FrontendPipelineManifest[]): void {
		this.pipelines = pipelines;
		this.firedTriggerNodes.clear();
	}

	getLoadedPipelines(): readonly FrontendPipelineManifest[] {
		return this.pipelines;
	}

	async emit(triggerKey: string, payload: Record<string, unknown> = {}): Promise<Array<{ slug: string; status: string; outputs: Record<string, unknown>; errorCode?: string }>> {
		const results: Array<{ slug: string; status: string; outputs: Record<string, unknown>; errorCode?: string }> = [];

		for (const pipeline of this.pipelines) {
			if (!pipeline.triggers.includes(triggerKey)) {
				continue;
			}
			results.push(await this.executePipeline(pipeline, triggerKey, payload));
		}

		return results;
	}

	attachBrowserListeners(): () => void {
		if (typeof window === 'undefined' || typeof document === 'undefined') {
			return () => {};
		}

		const cleanups: Array<() => void> = [];

		// 1. First user interaction
		const onFirstInteraction = () => {
			if (this.firstInteractionFired) return;
			this.firstInteractionFired = true;
			void this.emit('frontend.user.first_interaction', { timestamp: Date.now() });
		};
		for (const evt of ['pointerdown', 'keydown', 'scroll'] as const) {
			window.addEventListener(evt, onFirstInteraction, { once: true, passive: true });
			cleanups.push(() => window.removeEventListener(evt, onFirstInteraction));
		}

		// 2. Page loaded
		void this.emit('frontend.page.loaded', { url: window.location?.href ?? '' });

		// 3. Scroll depth
		const reachedDepths = new Set<number>();
		const onScroll = () => {
			const doc = document.documentElement;
			const max = doc.scrollHeight - window.innerHeight;
			if (max <= 0) return;
			const pct = Math.min(100, Math.round((window.scrollY / max) * 100));
			for (const threshold of [25, 50, 75, 100]) {
				if (pct >= threshold && !reachedDepths.has(threshold)) {
					reachedDepths.add(threshold);
					void this.emit('frontend.page.scroll_depth', { percent: threshold });
				}
			}
		};
		window.addEventListener('scroll', onScroll, { passive: true });
		cleanups.push(() => window.removeEventListener('scroll', onScroll));

		// 4. Exit intent
		const onMouseLeave = (e: MouseEvent) => {
			if (e.clientY <= 0) {
				void this.emit('frontend.exit_intent', { timestamp: Date.now() });
			}
		};
		document.addEventListener('mouseleave', onMouseLeave);
		cleanups.push(() => document.removeEventListener('mouseleave', onMouseLeave));

		// 5. Element clicked delegation
		const onClick = (e: Event) => {
			const target = e.target as HTMLElement | null;
			if (!target) return;
			void this.emit('frontend.element.clicked', {
				event: { tag: target.tagName, id: target.id, className: target.className },
			});
		};
		document.addEventListener('click', onClick, { passive: true });
		cleanups.push(() => document.removeEventListener('click', onClick));

		// 6. Selective time-on-page timers driven by loaded trigger nodes
		const configuredDelays = new Set<number>();
		const configuredSelectors = new Set<string>();
		for (const pipeline of this.pipelines) {
			for (const node of pipeline.nodes) {
				if (node.kind !== 'trigger') continue;
				if (node.key === 'frontend.page.time_on_page') {
					const rawSec = toNumeric(node.config?.delaySeconds ?? node.config?.seconds);
					if (rawSec !== null && rawSec >= 0 && rawSec <= 3600) {
						configuredDelays.add(rawSec);
					}
				} else if (node.key === 'frontend.element.visible') {
					const sel = typeof node.config?.selector === 'string' ? node.config.selector.trim() : '';
					if (sel) {
						configuredSelectors.add(sel);
					}
				}
			}
		}

		for (const seconds of configuredDelays) {
			const timer = window.setTimeout(() => {
				void this.emit('frontend.page.time_on_page', { seconds });
			}, Math.round(seconds * 1000));
			cleanups.push(() => window.clearTimeout(timer));
		}

		// 7. Selective IntersectionObserver for element.visible trigger nodes
		if (configuredSelectors.size > 0 && typeof IntersectionObserver === 'function') {
			const selectorByEl = new Map<Element, string[]>();
			const observer = new IntersectionObserver((entries) => {
				for (const entry of entries) {
					if (!entry.isIntersecting) continue;
					const selectors = selectorByEl.get(entry.target) ?? [];
					for (const selector of selectors) {
						void this.emit('frontend.element.visible', {
							selector,
							event: { tag: entry.target.tagName, id: entry.target.id },
						});
					}
					observer.unobserve(entry.target);
				}
			});
			for (const selector of configuredSelectors) {
				try {
					document.querySelectorAll(selector).forEach((el) => {
						const list = selectorByEl.get(el) ?? [];
						list.push(selector);
						selectorByEl.set(el, list);
						observer.observe(el);
					});
				} catch {
					// Ignore invalid CSS selectors in pipeline config
				}
			}
			cleanups.push(() => observer.disconnect());
		}

		// 8. Custom domain events (Cart, Forms, Consent, Wishlist, Popups)
		const customEvents: Array<[string, string]> = [
			['iikiti:cart:added', 'frontend.cart.item_added'],
			['iikiti:cart:removed', 'frontend.cart.item_removed'],
			['iikiti:cart:updated', 'frontend.cart.updated'],
			['iikiti:checkout:step_viewed', 'frontend.checkout.step_viewed'],
			['iikiti:wishlist:updated', 'frontend.wishlist.updated'],
			['iikiti:form:started', 'frontend.form.started'],
			['iikiti:form:field_changed', 'frontend.form.field_changed'],
			['iikiti:form:step_changed', 'frontend.form.step_changed'],
			['iikiti:form:submitted', 'frontend.form.submitted'],
			['iikiti:consent:changed', 'frontend.consent.changed'],
			['iikiti:popup:displayed', 'popups.displayed'],
			['iikiti:popup:dismissed', 'popups.dismissed'],
			['iikiti:popup:converted', 'popups.converted'],
		];

		for (const [domEvent, triggerKey] of customEvents) {
			const handler = (e: Event) => {
				const detail = (e as CustomEvent).detail;
				void this.emit(triggerKey, typeof detail === 'object' && detail !== null ? detail : {});
			};
			window.addEventListener(domEvent, handler);
			cleanups.push(() => window.removeEventListener(domEvent, handler));
		}

		return () => {
			for (const fn of cleanups) fn();
		};
	}

	private async executePipeline(
		pipeline: FrontendPipelineManifest,
		triggerKey: string,
		payload: Record<string, unknown>,
	): Promise<{ slug: string; status: string; outputs: Record<string, unknown>; errorCode?: string }> {
		const order = this.topologicalSort(pipeline);
		if (order === null) {
			this.options.onError?.(pipeline.slug, 'cycle_detected', 'Pipeline graph contains a cycle.');
			return { slug: pipeline.slug, status: 'failed', outputs: {}, errorCode: 'cycle_detected' };
		}

		const nodesById = new Map(pipeline.nodes.map((n) => [n.id, n]));
		const outputsByNode = new Map<string, Record<string, unknown>>();
		const activeNodes = new Set<string>();
		let executions = 0;

		for (const node of pipeline.nodes) {
			if (node.kind === 'trigger' && node.key === triggerKey) {
				if (!this.matchesTriggerConfig(pipeline.slug, node, payload)) {
					continue;
				}
				outputsByNode.set(node.id, payload);
				activeNodes.add(node.id);
			}
		}

		if (activeNodes.size === 0) {
			return { slug: pipeline.slug, status: 'skipped', outputs: {} };
		}

		const skipNodes = new Set<string>();
		for (let idx = 0; idx < order.length; idx++) {
			const nodeId = order[idx];
			if (skipNodes.has(nodeId)) continue;
			const node = nodesById.get(nodeId);
			if (!node || node.kind === 'trigger') continue;

			const [reachable, inputs] = this.collectInputs(pipeline, nodeId, activeNodes, outputsByNode);
			if (!reachable) continue;

			if (++executions > MAX_NODE_EXECUTIONS) {
				this.options.onError?.(pipeline.slug, 'execution_budget_exceeded', 'Max node executions exceeded.');
				return { slug: pipeline.slug, status: 'failed', outputs: {}, errorCode: 'execution_budget_exceeded' };
			}

			let res: NodeExecutionResult;
			try {
				res = await this.executeNode(node, inputs);
			} catch (err) {
				const msg = err instanceof Error ? err.message : String(err);
				this.options.onError?.(pipeline.slug, 'node_exception', msg);
				return { slug: pipeline.slug, status: 'failed', outputs: Object.fromEntries(outputsByNode), errorCode: 'node_exception' };
			}

			if (res.status === 'stop_silently') {
				return { slug: pipeline.slug, status: 'stopped_silently', outputs: Object.fromEntries(outputsByNode) };
			}
			if (res.status === 'throw_error') {
				const code = res.errorCode ?? 'pipeline_error';
				const msg = res.errorMessage ?? 'Pipeline node threw an error.';
				this.options.onError?.(pipeline.slug, code, msg);
				return { slug: pipeline.slug, status: 'failed', outputs: Object.fromEntries(outputsByNode), errorCode: code };
			}

			// Bounded per-item fan-out for core.flow.split -> downstream -> core.flow.combine
			if (node.key === 'core.flow.split' && Array.isArray(res.outputs?.items)) {
				const items = res.outputs.items as unknown[];
				activeNodes.add(node.id);
				const scopeNodes: string[] = [];
				let combineId: string | null = null;
				for (let j = idx + 1; j < order.length; j++) {
					const cid = order[j];
					const cnode = nodesById.get(cid);
					if (cnode?.key === 'core.flow.combine') {
						combineId = cid;
						break;
					}
					scopeNodes.push(cid);
					skipNodes.add(cid);
				}

				const collected: unknown[] = [];
				for (let itemIdx = 0; itemIdx < items.length; itemIdx++) {
					const itemVal = items[itemIdx];
					const iterOutputs = new Map(outputsByNode);
					const iterActive = new Set(activeNodes);
					iterOutputs.set(node.id, { item: itemVal, index: itemIdx, total: items.length, items });
					let lastVal: unknown = itemVal;
					let stoppedItem = false;

					for (const sId of scopeNodes) {
						const sNode = nodesById.get(sId);
						if (!sNode) continue;
						const [sReach, sInputs] = this.collectInputs(pipeline, sId, iterActive, iterOutputs);
						if (!sReach) continue;
						if (++executions > MAX_NODE_EXECUTIONS) {
							this.options.onError?.(pipeline.slug, 'execution_budget_exceeded', 'Max node executions exceeded.');
							return { slug: pipeline.slug, status: 'failed', outputs: {}, errorCode: 'execution_budget_exceeded' };
						}
						const sRes = await this.executeNode(sNode, sInputs);
						if (sRes.status === 'throw_error') {
							this.options.onError?.(pipeline.slug, sRes.errorCode ?? 'split_item_error', sRes.errorMessage ?? 'Split item failed.');
							return { slug: pipeline.slug, status: 'failed', outputs: Object.fromEntries(outputsByNode), errorCode: sRes.errorCode ?? 'split_item_error' };
						}
						if (sRes.status === 'stop_silently') {
							stoppedItem = true;
							break;
						}
						iterOutputs.set(sId, sRes.outputs ?? {});
						iterActive.add(sId);
						lastVal = sRes.outputs?.result ?? sRes.outputs?.out ?? sRes.outputs;
					}
					if (!stoppedItem) {
						collected.push(lastVal);
					}
				}

				outputsByNode.set(node.id, { items: collected, total: collected.length });
				if (combineId) {
					for (const sId of scopeNodes) {
						outputsByNode.set(sId, { result: collected, out: collected, items: collected });
						activeNodes.add(sId);
					}
				}
				continue;
			}

			const out: Record<string, unknown> = { ...(res.outputs ?? {}) };
			if (res.activeBranches) {
				out.__active_branches = res.activeBranches;
			}
			outputsByNode.set(node.id, out);
			activeNodes.add(node.id);
		}

		return { slug: pipeline.slug, status: 'completed', outputs: Object.fromEntries(outputsByNode) };
	}

	private matchesTriggerConfig(pipelineSlug: string, node: FrontendPipelineNode, payload: Record<string, unknown>): boolean {
		const cfg = node.config ?? {};
		const fireKey = `${pipelineSlug}::${node.id}`;

		if (node.key === 'frontend.page.scroll_depth') {
			const threshold = toNumeric(cfg.percent);
			if (threshold !== null) {
				const actual = toNumeric(payload.percent);
				if (actual === null || actual < threshold) {
					return false;
				}
				if (this.firedTriggerNodes.has(fireKey)) {
					return false;
				}
				this.firedTriggerNodes.add(fireKey);
			}
			return true;
		}

		if (node.key === 'frontend.page.time_on_page') {
			const expectedSec = toNumeric(cfg.delaySeconds ?? cfg.seconds);
			if (expectedSec !== null) {
				const actualSec = toNumeric(payload.seconds);
				if (actualSec === null || actualSec !== expectedSec) {
					return false;
				}
				if (this.firedTriggerNodes.has(fireKey)) {
					return false;
				}
				this.firedTriggerNodes.add(fireKey);
			}
			return true;
		}

		if (node.key === 'frontend.element.visible') {
			const expectedSelector = typeof cfg.selector === 'string' ? cfg.selector.trim() : '';
			if (expectedSelector !== '') {
				return payload.selector === expectedSelector;
			}
			return true;
		}

		return true;
	}

	private collectInputs(
		pipeline: FrontendPipelineManifest,
		nodeId: string,
		activeNodes: Set<string>,
		outputsByNode: Map<string, Record<string, unknown>>,
	): [boolean, Record<string, unknown>] {
		const incoming = pipeline.edges.filter((e) => e.targetNodeId === nodeId);
		if (incoming.length === 0) {
			return [false, Object.create(null)];
		}

		let reachable = false;
		const inputs: Record<string, unknown> = Object.create(null);
		const counts: Record<string, number> = Object.create(null);

		for (const edge of incoming) {
			if (!activeNodes.has(edge.sourceNodeId)) continue;
			if (BLOCKED_KEYS.has(edge.sourceSocket) || BLOCKED_KEYS.has(edge.targetSocket)) continue;

			const srcOut = outputsByNode.get(edge.sourceNodeId) ?? {};
			const branches = srcOut.__active_branches;
			if (Array.isArray(branches) && !branches.includes(edge.sourceSocket)) {
				continue;
			}
			reachable = true;
			if (Object.hasOwn(srcOut, edge.sourceSocket)) {
				const t = edge.targetSocket;
				counts[t] = (counts[t] ?? 0) + 1;
				if (counts[t] === 1) {
					inputs[t] = srcOut[edge.sourceSocket];
				} else if (counts[t] === 2) {
					inputs[t] = [inputs[t], srcOut[edge.sourceSocket]];
				} else {
					(inputs[t] as unknown[]).push(srcOut[edge.sourceSocket]);
				}
			}
		}

		return [reachable, inputs];
	}

	private async executeNode(node: FrontendPipelineNode, inputs: Record<string, unknown>): Promise<NodeExecutionResult> {
		const cfg = node.config ?? {};
		const unwrapped = (typeof inputs.in === 'object' && inputs.in !== null && !Array.isArray(inputs.in))
			? { ...(inputs.in as Record<string, unknown>), ...inputs }
			: inputs;

		switch (node.key) {
			case 'core.condition.if': {
				const matched = evaluateCondition((cfg.rule as Record<string, unknown>) ?? {}, unwrapped);
				return { status: 'continue', outputs: { matched, payload: inputs }, activeBranches: [matched ? 'true' : 'false'] };
			}
			case 'core.condition.switch': {
				const field = typeof cfg.field === 'string' ? cfg.field : 'value';
				const actual = resolvePath(unwrapped, field);
				const cases = (typeof cfg.cases === 'object' && cfg.cases !== null) ? (cfg.cases as Record<string, unknown>) : {};
				for (const [k, expected] of Object.entries(cases)) {
					if (actual === expected) {
						return { status: 'continue', outputs: { value: actual }, activeBranches: [k] };
					}
				}
				return { status: 'continue', outputs: { value: actual }, activeBranches: ['default'] };
			}
			case 'core.condition.gate': {
				const passed = evaluateCondition((cfg.rule as Record<string, unknown>) ?? {}, unwrapped);
				if (passed) return { status: 'continue', outputs: { out: inputs.in ?? inputs } };
				if (cfg.onFail === 'throw_error') {
					return {
						status: 'throw_error',
						errorCode: String(cfg.errorCode ?? 'gate_failed'),
						errorMessage: String(cfg.errorMessage ?? 'Condition gate failed.'),
					};
				}
				return { status: 'stop_silently' };
			}
			case 'core.condition.consent_check': {
				const category = String(cfg.category ?? 'analytics');
				const granted = this.options.hasConsent?.(category) ?? false;
				return { status: 'continue', outputs: { granted_flag: granted, category }, activeBranches: [granted ? 'granted' : 'denied'] };
			}
			case 'core.flow.stop':
				return cfg.mode === 'error'
					? { status: 'throw_error', errorCode: String(cfg.errorCode ?? 'stopped'), errorMessage: String(cfg.errorMessage ?? 'Stopped.') }
					: { status: 'stop_silently' };
			case 'core.merge.join':
				return { status: 'continue', outputs: { out: inputs } };
			case 'core.util.string': {
				const op = String(cfg.operation ?? 'trim');
				const str = String(inputs.value ?? cfg.value ?? '');
				switch (op) {
					case 'trim': return { status: 'continue', outputs: { result: str.trim() } };
					case 'lower': return { status: 'continue', outputs: { result: str.toLowerCase() } };
					case 'upper': return { status: 'continue', outputs: { result: str.toUpperCase() } };
					case 'slugify': return { status: 'continue', outputs: { result: str.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') } };
					case 'concat': return { status: 'continue', outputs: { result: str + String(inputs.append ?? cfg.append ?? '') } };
					case 'truncate': return { status: 'continue', outputs: { result: str.slice(0, Math.max(0, Number(cfg.length ?? 100))) } };
					case 'replace': return { status: 'continue', outputs: { result: str.split(String(cfg.search ?? '')).join(String(cfg.replace ?? '')) } };
					case 'split': return { status: 'continue', outputs: { list: String(cfg.delimiter ?? ',') === '' ? [str] : str.split(String(cfg.delimiter ?? ',')) } };
					case 'join': return { status: 'continue', outputs: { result: Array.isArray(inputs.list) ? inputs.list.map(String).join(String(cfg.delimiter ?? ',')) : str } };
					case 'url_encode': return { status: 'continue', outputs: { result: encodeURIComponent(str) } };
					case 'base64_encode': return { status: 'continue', outputs: { result: btoa(str) } };
					case 'base64_decode':
						try {
							return { status: 'continue', outputs: { result: atob(str) } };
						} catch {
							return { status: 'throw_error', errorCode: 'invalid_base64', errorMessage: 'Invalid base64 string.' };
						}
					case 'template': {
						const tpl = String(cfg.template ?? str);
						const rendered = tpl.replace(/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/g, (_m, k) => {
							const v = resolvePath(unwrapped, k);
							return v !== undefined && v !== null ? String(v) : '';
						});
						return { status: 'continue', outputs: { result: rendered } };
					}
					default:
						return { status: 'throw_error', errorCode: 'invalid_string_operation', errorMessage: `Unsupported string operation "${op}".` };
				}
			}
			case 'core.util.number': {
				const op = String(cfg.operation ?? 'add');
				const a = toNumeric(inputs.a ?? cfg.a) ?? 0;
				const b = toNumeric(inputs.b ?? cfg.b) ?? 0;
				switch (op) {
					case 'add': return { status: 'continue', outputs: { result: a + b } };
					case 'subtract': return { status: 'continue', outputs: { result: a - b } };
					case 'multiply': return { status: 'continue', outputs: { result: a * b } };
					case 'divide':
						if (b === 0) return { status: 'throw_error', errorCode: 'division_by_zero', errorMessage: 'Cannot divide by zero.' };
						return { status: 'continue', outputs: { result: a / b } };
					case 'modulo':
						if (b === 0) return { status: 'throw_error', errorCode: 'division_by_zero', errorMessage: 'Cannot compute modulo by zero.' };
						return { status: 'continue', outputs: { result: a % b } };
					case 'round': {
						const p = Math.pow(10, Number(cfg.precision ?? 0));
						return { status: 'continue', outputs: { result: Math.round(a * p) / p } };
					}
					case 'floor': return { status: 'continue', outputs: { result: Math.floor(a) } };
					case 'ceil': return { status: 'continue', outputs: { result: Math.ceil(a) } };
					case 'abs': return { status: 'continue', outputs: { result: Math.abs(a) } };
					case 'min': return { status: 'continue', outputs: { result: Math.min(a, b) } };
					case 'max': return { status: 'continue', outputs: { result: Math.max(a, b) } };
					case 'clamp': return { status: 'continue', outputs: { result: Math.max(Number(cfg.min ?? 0), Math.min(Number(cfg.max ?? 100), a)) } };
					case 'format_number': return { status: 'continue', outputs: { formatted: a.toFixed(Number(cfg.decimals ?? 2)) } };
					case 'format_currency': return { status: 'continue', outputs: { formatted: `${String(cfg.symbol ?? '$')}${a.toFixed(Number(cfg.decimals ?? 2))}` } };
					default:
						return { status: 'throw_error', errorCode: 'invalid_number_operation', errorMessage: `Unsupported number operation "${op}".` };
				}
			}
			case 'core.util.array': {
				const list = Array.isArray(inputs.list) ? [...inputs.list] : [];
				const op = String(cfg.operation ?? 'length');
				switch (op) {
					case 'length': return { status: 'continue', outputs: { count: list.length } };
					case 'first': return { status: 'continue', outputs: { item: list[0] ?? null } };
					case 'last': return { status: 'continue', outputs: { item: list.length ? list[list.length - 1] : null } };
					case 'unique': return { status: 'continue', outputs: { list: Array.from(new Set(list)) } };
					case 'slice': return { status: 'continue', outputs: { list: list.slice(Number(cfg.offset ?? 0), cfg.length !== undefined ? Number(cfg.offset ?? 0) + Number(cfg.length) : undefined) } };
					case 'concat': return { status: 'continue', outputs: { list: list.concat(Array.isArray(inputs.other) ? inputs.other : []) } };
					case 'flatten': return { status: 'continue', outputs: { list: list.flat(1) } };
					case 'includes': return { status: 'continue', outputs: { matched: list.includes(inputs.needle ?? cfg.needle) } };
					case 'pluck':
					case 'map_field': {
						const field = String(cfg.field ?? '');
						return { status: 'continue', outputs: { list: list.map((item) => (typeof item === 'object' && item !== null ? resolvePath(item as Record<string, unknown>, field) : null)) } };
					}
					case 'filter': {
						const rule = (cfg.rule as Record<string, unknown>) ?? {};
						return { status: 'continue', outputs: { list: list.filter((item) => evaluateCondition(rule, typeof item === 'object' && item !== null ? (item as Record<string, unknown>) : { value: item })) } };
					}
					case 'find': {
						const rule = (cfg.rule as Record<string, unknown>) ?? {};
						return { status: 'continue', outputs: { item: list.find((item) => evaluateCondition(rule, typeof item === 'object' && item !== null ? (item as Record<string, unknown>) : { value: item })) ?? null } };
					}
					case 'sort': {
						const dir = String(cfg.direction ?? 'asc').toLowerCase() === 'desc' ? -1 : 1;
						return { status: 'continue', outputs: { list: list.sort((x, y) => (String(x) < String(y) ? -dir : String(x) > String(y) ? dir : 0)) } };
					}
					default:
						return { status: 'throw_error', errorCode: 'invalid_array_operation', errorMessage: `Unsupported array operation "${op}".` };
				}
			}
			case 'core.flow.split': {
				const list = Array.isArray(inputs.list) ? inputs.list : [];
				const maxItems = Math.min(MAX_SPLIT_ITEMS, Math.max(1, Number(cfg.maxItems ?? MAX_SPLIT_ITEMS)));
				if (list.length > maxItems) {
					return { status: 'throw_error', errorCode: 'split_limit_exceeded', errorMessage: `Split exceeded ${maxItems} items.` };
				}
				return { status: 'continue', outputs: { items: list, total: list.length } };
			}
			case 'core.flow.combine': {
				const items = Array.isArray(inputs.items) ? inputs.items : Object.values(inputs);
				const mode = String(cfg.mode ?? 'collect_list');
				switch (mode) {
					case 'collect_list': return { status: 'continue', outputs: { list: items, count: items.length } };
					case 'count': return { status: 'continue', outputs: { count: items.length } };
					case 'sum': return { status: 'continue', outputs: { result: items.reduce<number>((acc, v) => acc + (toNumeric(v) ?? 0), 0) } };
					case 'join_string': return { status: 'continue', outputs: { result: items.map(String).join(String(cfg.delimiter ?? ',')) } };
					case 'merge_object': {
						const merged: Record<string, unknown> = Object.create(null);
						for (const it of items) {
							if (typeof it === 'object' && it !== null && !Array.isArray(it)) {
								for (const [k, v] of Object.entries(it)) {
									if (!BLOCKED_KEYS.has(k)) merged[k] = v;
								}
							}
						}
						return { status: 'continue', outputs: { record: merged } };
					}
					default:
						return { status: 'throw_error', errorCode: 'invalid_combine_mode', errorMessage: `Unsupported combine mode "${mode}".` };
				}
			}
			case 'core.transform.json_parse':
				try {
					return { status: 'continue', outputs: { json: JSON.parse(String(inputs.value ?? '')) } };
				} catch {
					return { status: 'throw_error', errorCode: 'invalid_json', errorMessage: 'Invalid JSON input.' };
				}
			case 'core.transform.json_stringify':
				return { status: 'continue', outputs: { result: JSON.stringify(inputs.value ?? inputs) } };
			case 'core.transform.map_fields': {
				const mapping = (typeof cfg.mapping === 'object' && cfg.mapping !== null) ? (cfg.mapping as Record<string, string>) : {};
				const src = (typeof inputs.record === 'object' && inputs.record !== null) ? (inputs.record as Record<string, unknown>) : inputs;
				const mapped: Record<string, unknown> = Object.create(null);
				for (const [targetKey, sourcePath] of Object.entries(mapping)) {
					if (!BLOCKED_KEYS.has(targetKey) && typeof sourcePath === 'string') {
						mapped[targetKey] = resolvePath(src, sourcePath);
					}
				}
				return { status: 'continue', outputs: { record: mapped } };
			}
			case 'frontend.ui.show_toast': {
				const msg = String(inputs.message ?? cfg.message ?? '');
				this.options.onToast?.(msg, String(cfg.level ?? 'info'));
				return { status: 'continue', outputs: { shown: true } };
			}
			case 'frontend.ui.open_modal': {
				this.options.onModal?.(String(cfg.modalId ?? ''), inputs);
				return { status: 'continue', outputs: { opened: true } };
			}
			case 'frontend.ui.toggle_class': {
				if (typeof document !== 'undefined' && typeof cfg.selector === 'string' && typeof cfg.className === 'string') {
					document.querySelector(cfg.selector)?.classList.toggle(cfg.className);
				}
				return { status: 'continue', outputs: { out: true } };
			}
			case 'frontend.ui.set_text': {
				if (typeof document !== 'undefined' && typeof cfg.selector === 'string') {
					const el = document.querySelector(cfg.selector);
					if (el) el.textContent = String(inputs.text ?? cfg.text ?? '');
				}
				return { status: 'continue', outputs: { out: true } };
			}
			case 'frontend.ui.set_field_value': {
				if (typeof document !== 'undefined' && typeof cfg.selector === 'string') {
					const el = document.querySelector(cfg.selector) as HTMLInputElement | null;
					if (el) el.value = String(inputs.value ?? cfg.value ?? '');
				}
				return { status: 'continue', outputs: { out: true } };
			}
			case 'frontend.ui.redirect': {
				const url = String(inputs.url ?? cfg.url ?? '');
				if (!isSafeRedirectUrl(url, this.options.allowedRedirectHosts)) {
					return { status: 'throw_error', errorCode: 'unsafe_redirect', errorMessage: 'Redirect URL blocked by safety policy.' };
				}
				if (typeof window !== 'undefined') {
					window.location.assign(url);
				}
				return { status: 'continue', outputs: { redirected: true } };
			}
			case 'frontend.storage.set_local':
			case 'frontend.storage.set_session': {
				const rawKey = String(cfg.key ?? '').trim();
				if (!rawKey) {
					return { status: 'throw_error', errorCode: 'empty_storage_key', errorMessage: 'Storage key must be non-empty.' };
				}
				const category = String(cfg.consentCategory ?? 'preferences').toLowerCase();
				if (ESSENTIAL_CONSENT_CATEGORIES.has(category) || !(this.options.hasConsent?.(category) ?? false)) {
					return { status: 'stop_silently' };
				}
				const storage = node.key === 'frontend.storage.set_local' ? globalThis.localStorage : globalThis.sessionStorage;
				storage?.setItem(`${STORAGE_PREFIX}${rawKey}`, String(inputs.value ?? cfg.value ?? ''));
				return { status: 'continue', outputs: { stored: true } };
			}
			case 'frontend.analytics.track': {
				const category = String(cfg.consentCategory ?? 'analytics').toLowerCase();
				if (ESSENTIAL_CONSENT_CATEGORIES.has(category) || !(this.options.hasConsent?.(category) ?? false)) {
					return { status: 'stop_silently' };
				}
				this.options.onAnalytics?.(String(cfg.eventName ?? 'pipeline_event'), inputs);
				return { status: 'continue', outputs: { tracked: true } };
			}
			case 'frontend.api.invoke_pipeline': {
				const slug = String(cfg.slug ?? '');
				if (!slug || !/^[a-z0-9_-]{1,120}$/i.test(slug)) {
					return { status: 'throw_error', errorCode: 'invalid_slug', errorMessage: 'Invalid target pipeline slug.' };
				}
				const fetchFn = this.options.fetchImpl ?? globalThis.fetch;
				const endpoint = `/api/pipelines/interactive/${encodeURIComponent(slug)}`;
				const startResp = await fetchFn(endpoint, { method: 'GET', credentials: 'same-origin' });
				if (!startResp.ok) {
					return { status: 'continue', outputs: { statusCode: startResp.status } };
				}
				const startData = (await startResp.json()) as { flowToken?: string; stepNonce?: string };
				if (!startData.stepNonce || !startData.flowToken) {
					return { status: 'continue', outputs: { statusCode: startResp.status } };
				}
				const headers: Record<string, string> = { 'Content-Type': 'application/json' };
				if (this.options.csrfToken) {
					headers['X-CSRF-Token'] = this.options.csrfToken;
				}
				const resp = await fetchFn(endpoint, {
					method: 'POST',
					credentials: 'same-origin',
					headers,
					body: JSON.stringify({ flowToken: startData.flowToken, stepNonce: startData.stepNonce, submission: inputs }),
				});
				return { status: 'continue', outputs: { statusCode: resp.status } };
			}
			default: {
				const customHandler = this.actionHandlers.get(node.key);
				if (customHandler) {
					return await customHandler(node, inputs);
				}
				return { status: 'throw_error', errorCode: 'unknown_frontend_node', errorMessage: `Unsupported frontend node "${node.key}".` };
			}
		}
	}

	private topologicalSort(pipeline: FrontendPipelineManifest): string[] | null {
		const inDegree = new Map<string, number>();
		const adj = new Map<string, string[]>();
		for (const n of pipeline.nodes) {
			inDegree.set(n.id, 0);
			adj.set(n.id, []);
		}
		for (const e of pipeline.edges) {
			if (!inDegree.has(e.sourceNodeId) || !inDegree.has(e.targetNodeId)) continue;
			adj.get(e.sourceNodeId)!.push(e.targetNodeId);
			inDegree.set(e.targetNodeId, (inDegree.get(e.targetNodeId) ?? 0) + 1);
		}
		const queue: string[] = [];
		for (const [id, deg] of inDegree) {
			if (deg === 0) queue.push(id);
		}
		const order: string[] = [];
		while (queue.length > 0) {
			const cur = queue.shift()!;
			order.push(cur);
			for (const next of adj.get(cur) ?? []) {
				const nd = (inDegree.get(next) ?? 1) - 1;
				inDegree.set(next, nd);
				if (nd === 0) queue.push(next);
			}
		}
		return order.length === pipeline.nodes.length ? order : null;
	}
}

declare global {
	interface Window {
		__iikitiPipelineRuntime?: FrontendPipelineRuntime;
		__iikitiPipelineRuntimeInit?: Promise<FrontendPipelineRuntime>;
	}
}

function defaultHasConsent(category: string): boolean {
	if (typeof navigator !== 'undefined' && (navigator as { globalPrivacyControl?: boolean }).globalPrivacyControl === true) {
		return false;
	}
	const consent = (typeof window !== 'undefined' ? (window as { iikiti?: { consent?: { isAllowed?: (c: string) => boolean } } }).iikiti?.consent : undefined);
	if (consent && typeof consent.isAllowed === 'function') {
		try {
			return consent.isAllowed(category);
		} catch {
			return false;
		}
	}
	return false;
}

/**
 * Lazily creates (or returns) the shared `FrontendPipelineRuntime` singleton,
 * hydrating active `FRONTEND` pipelines from `/api/pipelines/frontend-manifest`.
 */
export function getOrCreateSharedPipelineRuntime(options: RuntimeOptions = {}): Promise<FrontendPipelineRuntime> {
	if (typeof window === 'undefined') {
		return Promise.resolve(new FrontendPipelineRuntime({ hasConsent: defaultHasConsent, ...options }));
	}
	if (window.__iikitiPipelineRuntime) {
		if (options.actionHandlers) {
			for (const [key, handler] of Object.entries(options.actionHandlers)) {
				window.__iikitiPipelineRuntime.registerActionHandler(key, handler);
			}
		}
		return Promise.resolve(window.__iikitiPipelineRuntime);
	}
	if (window.__iikitiPipelineRuntimeInit) {
		return window.__iikitiPipelineRuntimeInit.then((runtime) => {
			if (options.actionHandlers) {
				for (const [key, handler] of Object.entries(options.actionHandlers)) {
					runtime.registerActionHandler(key, handler);
				}
			}
			return runtime;
		});
	}

	window.__iikitiPipelineRuntimeInit = (async () => {
		const runtime = new FrontendPipelineRuntime({
			hasConsent: options.hasConsent ?? defaultHasConsent,
			...options,
		});
		const fetchFn = options.fetchImpl ?? globalThis.fetch;
		try {
			const resp = await fetchFn('/api/pipelines/frontend-manifest', {
				method: 'GET',
				credentials: 'same-origin',
				headers: { Accept: 'application/json' },
			});
			if (resp.ok) {
				const data = (await resp.json()) as { pipelines?: FrontendPipelineManifest[] };
				if (Array.isArray(data.pipelines)) {
					runtime.loadManifest(data.pipelines);
				}
			}
		} catch {
			// Fail closed with empty manifest on network errors
		}
		window.__iikitiPipelineRuntime = runtime;
		runtime.attachBrowserListeners();
		return runtime;
	})();

	return window.__iikitiPipelineRuntimeInit;
}
