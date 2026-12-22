import { describe, expect, test } from 'bun:test';
import { FrequencyCapStore, MAX_CAP_ENTRIES, STORAGE_KEY } from '../frequency-cap';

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

describe('FrequencyCapStore', () => {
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

	test('persists capped state to localStorage with LRU cap when functional consent is granted', () => {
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

	test('suppresses after conversion when suppressAfterConversion is enabled', () => {
		const storage = createMemoryStorage();
		const store = new FrequencyCapStore({
			hasConsent: (c) => c === 'functional',
			isGpcActive: () => false,
			storage,
		});

		store.recordConversion('welcome', { suppressAfterConversion: true }, '/');
		expect(store.isEligible('welcome', { suppressAfterConversion: true }, '/')).toBe(false);
		expect(store.isEligible('welcome', { suppressAfterConversion: false }, '/')).toBe(true);
	});
});
