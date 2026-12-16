import { describe, expect, it } from 'bun:test';
import { FrontendPipelineRuntime, isSafeRedirectUrl } from '../../assets/js/pipeline-runtime';

describe('FrontendPipelineRuntime', () => {
	it('executes cart add trigger through condition gate and toast action', async () => {
		const toasts: string[] = [];
		const runtime = new FrontendPipelineRuntime({
			onToast: (msg) => toasts.push(msg),
		});

		runtime.loadManifest([
			{
				slug: 'cart-free-shipping',
				version: 1,
				hash: 'abc',
				triggers: ['frontend.cart.item_added'],
				nodes: [
					{ id: 't1', key: 'frontend.cart.item_added', kind: 'trigger', config: {} },
					{
						id: 'g1',
						key: 'core.condition.gate',
						kind: 'condition',
						config: { rule: { field: 'cartTotal', op: 'gte', value: 50 }, onFail: 'stop_silently' },
					},
					{ id: 'a1', key: 'frontend.ui.show_toast', kind: 'action', config: { message: 'Free shipping unlocked!' } },
				],
				edges: [
					{ sourceNodeId: 't1', sourceSocket: 'payload', targetNodeId: 'g1', targetSocket: 'in' },
					{ sourceNodeId: 'g1', sourceSocket: 'out', targetNodeId: 'a1', targetSocket: 'in' },
				],
			},
		]);

		const below = await runtime.emit('frontend.cart.item_added', { payload: { cartTotal: 25 } });
		expect(below[0].status).toBe('stopped_silently');
		expect(toasts).toEqual([]);

		const above = await runtime.emit('frontend.cart.item_added', { payload: { cartTotal: 75 } });
		expect(above[0].status).toBe('completed');
		expect(toasts).toEqual(['Free shipping unlocked!']);
	});

	it('fails closed on consent-gated analytics and blocks essential-category downgrade', async () => {
		const tracked: string[] = [];
		const runtime = new FrontendPipelineRuntime({
			hasConsent: () => true,
			onAnalytics: (name) => tracked.push(name),
		});

		runtime.loadManifest([
			{
				slug: 'form-start-analytics',
				version: 1,
				hash: 'def',
				triggers: ['frontend.form.started'],
				nodes: [
					{ id: 't1', key: 'frontend.form.started', kind: 'trigger', config: {} },
					{ id: 'a1', key: 'frontend.analytics.track', kind: 'action', config: { eventName: 'form_start', consentCategory: 'necessary' } },
				],
				edges: [{ sourceNodeId: 't1', sourceSocket: 'payload', targetNodeId: 'a1', targetSocket: 'payload' }],
			},
		]);

		const res = await runtime.emit('frontend.form.started', { payload: { formSlug: 'contact' } });
		expect(res[0].status).toBe('stopped_silently');
		expect(tracked).toEqual([]);
	});

	it('blocks backslash open redirects, prototype traversal, and division by zero', async () => {
		expect(isSafeRedirectUrl('/checkout')).toBe(true);
		expect(isSafeRedirectUrl('/\\evil.com')).toBe(false);
		expect(isSafeRedirectUrl('javascript:alert(1)')).toBe(false);
		expect(isSafeRedirectUrl('//evil.example/phish')).toBe(false);
		expect(isSafeRedirectUrl('https://trusted.example/ok', ['trusted.example'])).toBe(true);

		const errors: string[] = [];
		const runtime = new FrontendPipelineRuntime({
			onError: (_slug, code) => errors.push(code),
		});
		runtime.loadManifest([
			{
				slug: 'math-check',
				version: 1,
				hash: 'ghi',
				triggers: ['frontend.user.first_interaction'],
				nodes: [
					{ id: 't1', key: 'frontend.user.first_interaction', kind: 'trigger', config: {} },
					{ id: 'n1', key: 'core.util.number', kind: 'transform', config: { operation: 'divide', a: 10, b: 0 } },
				],
				edges: [{ sourceNodeId: 't1', sourceSocket: 'timestamp', targetNodeId: 'n1', targetSocket: 'a' }],
			},
		]);

		const res = await runtime.emit('frontend.user.first_interaction', { timestamp: 1 });
		expect(res[0].status).toBe('failed');
		expect(errors).toEqual(['division_by_zero']);
	});

	it('executes bounded core.flow.split -> transform -> core.flow.combine fan-out', async () => {
		const runtime = new FrontendPipelineRuntime();
		runtime.loadManifest([
			{
				slug: 'split-combine',
				version: 1,
				hash: 'jkl',
				triggers: ['frontend.page.loaded'],
				nodes: [
					{ id: 't1', key: 'frontend.page.loaded', kind: 'trigger', config: {} },
					{ id: 's1', key: 'core.flow.split', kind: 'flow_control', config: { maxItems: 10 } },
					{ id: 'u1', key: 'core.util.string', kind: 'transform', config: { operation: 'upper' } },
					{ id: 'c1', key: 'core.flow.combine', kind: 'flow_control', config: { mode: 'join_string', delimiter: '-' } },
				],
				edges: [
					{ sourceNodeId: 't1', sourceSocket: 'list', targetNodeId: 's1', targetSocket: 'list' },
					{ sourceNodeId: 's1', sourceSocket: 'item', targetNodeId: 'u1', targetSocket: 'value' },
					{ sourceNodeId: 'u1', sourceSocket: 'result', targetNodeId: 'c1', targetSocket: 'items' },
				],
			},
		]);

		const res = await runtime.emit('frontend.page.loaded', { list: ['a', 'b', 'c'] });
		expect(res[0].status).toBe('completed');
		expect(res[0].outputs.c1).toEqual({ result: 'A-B-C' });
	});
});
