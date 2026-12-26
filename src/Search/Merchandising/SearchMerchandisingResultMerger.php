<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Merchandising;

use iikiti\CMS\Search\Service\SearchHit;
use iikiti\CMS\Search\Service\SearchResult;

/**
 * Computes exact organic pagination windows and deterministically interleaves
 * verified pinned hits (including clamped tail pins) with organic results.
 */
final class SearchMerchandisingResultMerger
{
	/**
	 * @param list<array{position: int, objectType: string, objectId: int, ruleId: int, rulePriority: int, hit: SearchHit}> $eligiblePins
	 *
	 * @return array{organicLimit: int, organicOffset: int, discardOrganic: bool}
	 */
	public function computeOrganicWindow(int $limit, int $offset, array $eligiblePins): array
	{
		$safeLimit = max(1, $limit);
		$safeOffset = max(0, $offset);

		$pinsBeforeOffset = 0;
		$pinsInWindow = 0;
		foreach ($eligiblePins as $pin) {
			$pos = $pin['position'];
			if ($pos <= $safeOffset) {
				++$pinsBeforeOffset;
			} elseif ($pos <= $safeOffset + $safeLimit) {
				++$pinsInWindow;
			}
		}

		$organicOffset = max(0, $safeOffset - $pinsBeforeOffset);
		$discardOrganic = $pinsInWindow >= $safeLimit;
		$organicLimit = $discardOrganic ? 1 : max(1, $safeLimit - $pinsInWindow);

		return [
			'organicLimit' => $organicLimit,
			'organicOffset' => $organicOffset,
			'discardOrganic' => $discardOrganic,
		];
	}

	/**
	 * Compute final 0-based slot index for every eligible pin once `organicTotal` is known.
	 *
	 * Pins beyond `organicTotal + count(eligiblePins)` are clamped sequentially to the
	 * end of the merged list in `(position ASC, rulePriority ASC, ruleId ASC)` order so
	 * they never vanish across page boundaries.
	 *
	 * @param list<array{position: int, objectType: string, objectId: int, ruleId: int, rulePriority: int, hit: SearchHit}> $eligiblePins
	 *
	 * @return list<array{slot: int, pin: array{position: int, objectType: string, objectId: int, ruleId: int, rulePriority: int, hit: SearchHit}}>
	 */
	public function computeFinalPinSlots(array $eligiblePins, int $organicTotal): array
	{
		$sorted = $eligiblePins;
		usort($sorted, static function (array $a, array $b): int {
			$cmp = $a['position'] <=> $b['position'];
			if (0 !== $cmp) {
				return $cmp;
			}
			$cmp = $a['rulePriority'] <=> $b['rulePriority'];

			return 0 !== $cmp ? $cmp : ($a['ruleId'] <=> $b['ruleId']);
		});

		$occupied = [];
		$slots = [];
		$priorPinCount = 0;
		foreach ($sorted as $pin) {
			$desired = max(0, $pin['position'] - 1);
			$maxAllowed = max(0, $organicTotal + $priorPinCount);
			$slot = min($desired, $maxAllowed);
			while (isset($occupied[$slot])) {
				++$slot;
			}
			$occupied[$slot] = true;
			$slots[] = ['slot' => $slot, 'pin' => $pin];
			++$priorPinCount;
		}

		usort($slots, static fn (array $a, array $b): int => $a['slot'] <=> $b['slot']);

		return $slots;
	}

	/**
	 * @param list<array{position: int, objectType: string, objectId: int, ruleId: int, rulePriority: int, hit: SearchHit}> $eligiblePins
	 * @param list<array{position: int, objectType: string, objectId: int, ruleId: int, reason: string}>                    $skippedPins
	 */
	public function merge(
		SearchResult $organicResult,
		SearchMerchandisingPlan $plan,
		array $eligiblePins,
		array $skippedPins,
		int $requestedLimit,
		int $requestedOffset,
		bool $discardOrganic,
		bool $includeDebug,
		?int $overrideOrganicTotal = null,
	): SearchResult {
		$organicTotal = $overrideOrganicTotal ?? $organicResult->total;
		$total = $organicTotal + count($eligiblePins);
		$safeLimit = max(1, $requestedLimit);
		$safeOffset = max(0, $requestedOffset);

		$pinSlots = $this->computeFinalPinSlots($eligiblePins, $organicTotal);
		$windowEnd = $safeOffset + $safeLimit;

		$pinsInWindow = [];
		foreach ($pinSlots as $entry) {
			if ($entry['slot'] >= $safeOffset && $entry['slot'] < $windowEnd) {
				$pinsInWindow[$entry['slot']] = $entry['pin']['hit'];
			}
		}

		$organicHits = $discardOrganic ? [] : $organicResult->hits;
		$organicCursor = 0;
		$mergedHits = [];

		for ($slot = $safeOffset; $slot < $windowEnd; ++$slot) {
			if (isset($pinsInWindow[$slot])) {
				$mergedHits[] = $pinsInWindow[$slot];
				continue;
			}
			if (isset($organicHits[$organicCursor])) {
				$mergedHits[] = $organicHits[$organicCursor];
				++$organicCursor;
			}
		}

		$debug = null;
		if ($includeDebug) {
			$debug = [
				'originalQuery' => $plan->originalQuery,
				'effectiveQuery' => $plan->effectiveQuery,
				'queryRewritten' => $plan->queryRewritten,
				'appliedRewrites' => $plan->appliedRewrites,
				'synonymTokenGroups' => $plan->synonymTokenGroups,
				'matchedRules' => $plan->matchedRules,
				'appliedPins' => array_map(
					static fn (array $e): array => [
						'position' => $e['pin']['position'],
						'effectivePosition' => $e['slot'] + 1,
						'objectType' => $e['pin']['objectType'],
						'objectId' => $e['pin']['objectId'],
						'ruleId' => $e['pin']['ruleId'],
					],
					$pinSlots,
				),
				'skippedPins' => $skippedPins,
				'hiddenCount' => count($plan->hiddenTargets),
				'boostMultipliers' => $plan->boostMultipliers,
				'bannerCount' => count($plan->banners),
			];
		}

		return new SearchResult(
			hits: $mergedHits,
			total: $total,
			limit: $safeLimit,
			offset: $safeOffset,
			facets: $organicResult->facets,
			elapsedMs: $organicResult->elapsedMs,
			mode: $organicResult->mode,
			degraded: $organicResult->degraded,
			degradedReason: $organicResult->degradedReason,
			rewrittenQuery: $plan->queryRewritten ? $plan->effectiveQuery : null,
			banners: $plan->banners,
			merchandisingDebug: $debug,
		);
	}
}
