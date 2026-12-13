<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Service;

/**
 * Pure, deterministic SHA-256 bucketer mirrored bit-for-bit in `assets/frontend/bucketer.ts`.
 *
 * Uses the first 8 hex characters (32-bit unsigned big-endian integer) of SHA-256 modulo 10,000
 * basis points (0..9999) for traffic allocation, mutual exclusion, and weighted variant splits.
 */
final readonly class DeterministicBucketer
{
	public const int BASIS_POINTS = 10000;

	public function bucketBps(string $input): int
	{
		$hex = substr(hash('sha256', $input), 0, 8);
		$uint32 = (int) hexdec($hex);

		return $uint32 % self::BASIS_POINTS;
	}

	public function isInTrafficAllocation(string $salt, string $subjectKey, int $trafficAllocationBps): bool
	{
		if ($trafficAllocationBps <= 0) {
			return false;
		}
		if ($trafficAllocationBps >= self::BASIS_POINTS) {
			return true;
		}

		return $this->bucketBps($salt.':alloc:'.$subjectKey) < $trafficAllocationBps;
	}

	/**
	 * Deterministically assigns a subject to at most one experiment slug within a mutual exclusion group.
	 *
	 * @param list<string> $sortedExperimentSlugs
	 */
	public function selectExclusionGroupExperiment(int $siteId, string $exclusionGroup, string $subjectKey, array $sortedExperimentSlugs): ?string
	{
		if ([] === $sortedExperimentSlugs) {
			return null;
		}

		$slugs = array_values(array_unique($sortedExperimentSlugs));
		sort($slugs, SORT_STRING);
		$count = count($slugs);
		if (1 === $count) {
			return $slugs[0];
		}

		$bucket = $this->bucketBps($siteId.':excl:'.$exclusionGroup.':'.$subjectKey);
		$index = intdiv($bucket * $count, self::BASIS_POINTS);

		return $slugs[min($count - 1, $index)];
	}

	/**
	 * Selects a variant key given ordered `[['key' => string, 'weightBps' => int], ...]`.
	 *
	 * @param list<array{key: string, weightBps: int}> $variants
	 */
	public function selectVariant(string $salt, string $subjectKey, array $variants): ?string
	{
		if ([] === $variants) {
			return null;
		}

		$totalWeight = 0;
		foreach ($variants as $variant) {
			$totalWeight += max(0, $variant['weightBps']);
		}
		if ($totalWeight <= 0) {
			return null;
		}

		$raw = $this->bucketBps($salt.':var:'.$subjectKey);
		$target = intdiv($raw * $totalWeight, self::BASIS_POINTS);
		$cumulative = 0;
		foreach ($variants as $variant) {
			$weight = max(0, $variant['weightBps']);
			if ($weight <= 0) {
				continue;
			}
			$cumulative += $weight;
			if ($target < $cumulative) {
				return $variant['key'];
			}
		}

		return $variants[count($variants) - 1]['key'];
	}
}
