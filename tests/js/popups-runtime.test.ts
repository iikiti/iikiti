import { describe, expect, test } from 'bun:test';
import {
	FrequencyCapStore,
	MAX_CAP_ENTRIES,
	STORAGE_KEY,
} from '../../plugins/iikiti-popups-and-banners/assets/frontend/frequency-cap';
import { FrontendPipelineRuntime } from '../../assets/js/pipeline-runtime';

function createMemoryStorage(): Storage {
	const data = new Map<string, string>();
	return {
		get length() {
			return data.size;
		},
		clear() {
			data.clear();
		},
		getItem(key: string) {
			return data.get(key) ?? null;
		},
		key(index: number) {
			return Array.from(data.keys())[index] ?? null;
		},
		removeItem(key: string) {
			data.delete(key);
		},
		setItem(key: string, value: string) {
			data.set(key, value);
		},
	};
}

describe('iikiti-popups-and-banners FrequencyCapStore', () => {
	test('fails closed to in-memory storage when functional consent is denied', () => {
		const storage = createMemoryStorage();
		const store = new FrequencyCapStore({
			hasConsent: () => false,
			isGpcActive: () => false,
			storage,
		});

		store.recordImpression('promo-a', { maxImpressions: 1, windowHours: 24 }, '/');
		expect(storage.getItem(STORAGE_KEY)).toBeNull();
		expect(store.isEligible('promo-a', { maxImpressions: 1, windowHours: 24 }, '/')).toBe(false);
	});

	test('fails closed to in-memory storage when GPC is active even if consent reports true', () => {
		const storage = createMemoryStorage();
		const store = new FrequencyCapStore({
			hasConsent: () => true,
			isGpcActive: () => true,
			storage,
		});

		store.recordDismiss('promo-b', { cooldownHoursAfterDismiss: 24 }, '/');
		expect(storage.getItem(STORAGE_KEY)).toBeNull();
		expect(store.isEligible('promo-b', { cooldownHoursAfterDismiss: 24 }, '/')).toBe(false);
	});

	test('merges in-memory dismissals when functional consent is granted mid-session', () => {
		const storage = createMemoryStorage();
		let granted = false;
		const store = new FrequencyCapStore({
			hasConsent: (c) => c === 'functional' && granted,
			isGpcActive: () => false,
			storage,
		});

		store.recordDismiss('banner-1', { cooldownHoursAfterDismiss: 24 }, '/');
		expect(storage.getItem(STORAGE_KEY)).toBeNull();

		granted = true;
		expect(store.isEligible('banner-1', { cooldownHoursAfterDismiss: 24 }, '/')).toBe(false);
	});

	test('falls back consistently to memory when storage.setItem throws quota error', () => {
		const brokenStorage = createMemoryStorage();
		brokenStorage.setItem = () => {
			throw new Error('QuotaExceededError');
		};
		const store = new FrequencyCapStore({
			hasConsent: () => true,
			isGpcActive: () => false,
			storage: brokenStorage,
		});

		store.recordDismiss('modal-1', { cooldownHoursAfterDismiss: 24 }, '/');
		expect(store.isEligible('modal-1', { cooldownHoursAfterDismiss: 24 }, '/')).toBe(false);
	});

	test('treats windowHours <= 0 as a lifetime/session cap', () => {
		const storage = createMemoryStorage();
		const store = new FrequencyCapStore({
			hasConsent: () => true,
			isGpcActive: () => false,
			storage,
		});

		store.recordImpression('once', { maxImpressions: 1, windowHours: 0 }, '/');
		expect(store.isEligible('once', { maxImpressions: 1, windowHours: 0 }, '/')).toBe(false);
	});

	test('persists capped state with LRU eviction when functional consent is granted', () => {
		const storage = createMemoryStorage();
		let now = 1_700_000_000_000;
		const store = new FrequencyCapStore({
			hasConsent: (c) => c === 'functional',
			isGpcActive: () => false,
			now: () => now,
			storage,
		});

		for (let i = 0; i < MAX_CAP_ENTRIES + 5; i++) {
			now += 1000;
			store.recordImpression(`camp-${i}`, { maxImpressions: 3, windowHours: 24 }, '/');
		}

		const raw = storage.getItem(STORAGE_KEY);
		expect(raw).not.toBeNull();
		const parsed = JSON.parse(raw!) as Record<string, unknown>;
		expect(Object.keys(parsed).length).toBe(MAX_CAP_ENTRIES);
		expect(parsed['camp-0']).toBeUndefined();
		expect(parsed[`camp-${MAX_CAP_ENTRIES + 4}`]).toBeDefined();
	});
});

describe('FrontendPipelineRuntime trigger config filtering & actionHandlers', () => {
	test('filters scroll_depth, time_on_page, and element.visible trigger nodes by config', async () => {
		const shown: string[] = [];
		const runtime = new FrontendPipelineRuntime({
			actionHandlers: {
				'popups.show': (_node, inputs) => {
					shown.push(String(inputs.campaignSlug ?? _node.config?.campaignSlug ?? ''));
					return { status: 'continue', outputs: { shown: true } };
				},
			},
		});

		runtime.loadManifest([
			{
				slug: 'scroll-75',
				version: 1,
				hash: 'h1',
				triggers: ['frontend.page.scroll_depth'],
				nodes: [
					{ id: 't1', key: 'frontend.page.scroll_depth', kind: 'trigger', config: { percent: 75 } },
					{ id: 'a1', key: 'popups.show', kind: 'action', config: { campaignSlug: 'scroll-75' } },
				],
				edges: [{ sourceNodeId: 't1', sourceSocket: 'percent', targetNodeId: 'a1', targetSocket: 'in' }],
			},
			{
				slug: 'delay-30',
				version: 1,
				hash: 'h2',
				triggers: ['frontend.page.time_on_page'],
				nodes: [
					{ id: 't1', key: 'frontend.page.time_on_page', kind: 'trigger', config: { delaySeconds: 30 } },
					{ id: 'a1', key: 'popups.show', kind: 'action', config: { campaignSlug: 'delay-30' } },
				],
				edges: [{ sourceNodeId: 't1', sourceSocket: 'seconds', targetNodeId: 'a1', targetSocket: 'in' }],
			},
			{
				slug: 'vis-footer',
				version: 1,
				hash: 'h3',
				triggers: ['frontend.element.visible'],
				nodes: [
					{ id: 't1', key: 'frontend.element.visible', kind: 'trigger', config: { selector: '#footer' } },
					{ id: 'a1', key: 'popups.show', kind: 'action', config: { campaignSlug: 'vis-footer' } },
				],
				edges: [{ sourceNodeId: 't1', sourceSocket: 'event', targetNodeId: 'a1', targetSocket: 'in' }],
			},
		]);

		await runtime.emit('frontend.page.scroll_depth', { percent: 25 });
		await runtime.emit('frontend.page.time_on_page', { seconds: 5 });
		await runtime.emit('frontend.element.visible', { selector: '#hero' });
		expect(shown).toEqual([]);

		await runtime.emit('frontend.page.scroll_depth', { percent: 75 });
		await runtime.emit('frontend.page.scroll_depth', { percent: 100 }); // fired-once
		await runtime.emit('frontend.page.time_on_page', { seconds: 30 });
		await runtime.emit('frontend.element.visible', { selector: '#footer' });
		expect(shown).toEqual(['scroll-75', 'delay-30', 'vis-footer']);
	});
});
