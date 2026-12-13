import { describe, expect, test } from 'bun:test';
import { bucketBps, isInTrafficAllocation, selectExclusionGroupExperiment, selectVariant } from '../../plugins/iikiti-experiments/assets/frontend/bucketer.ts';

describe('iikiti-experiments deterministic bucketer', () => {
	test('matches exact PHP SHA-256 parity vectors (ASCII, UTF-8, multi-block)', () => {
		expect(bucketBps('parity-vector-1')).toBe(5961);
		expect(bucketBps('utf8-café-🚀')).toBe(7565);
		expect(bucketBps('a'.repeat(80))).toBe(9704);
	});

	test('respects traffic allocation boundaries', () => {
		expect(isInTrafficAllocation('s', 'u:1', 0)).toBe(false);
		expect(isInTrafficAllocation('s', 'u:1', 10000)).toBe(true);
	});

	test('selects exclusion group experiment deterministically regardless of input order', () => {
		const a = selectExclusionGroupExperiment(1, 'hero', 'v:abc', ['exp-b', 'exp-a', 'exp-c']);
		const b = selectExclusionGroupExperiment(1, 'hero', 'v:abc', ['exp-c', 'exp-a', 'exp-b']);
		expect(a).toBe(b);
		expect(['exp-a', 'exp-b', 'exp-c']).toContain(a);
	});

	test('selects variants deterministically by weight', () => {
		const variants = [
			{ key: 'control', weightBps: 5000 },
			{ key: 'variant_a', weightBps: 5000 },
		];
		const first = selectVariant('salt1', 'v:abc', variants);
		const second = selectVariant('salt1', 'v:abc', variants);
		expect(first).toBe(second);
		expect(['control', 'variant_a']).toContain(first);
	});
});
