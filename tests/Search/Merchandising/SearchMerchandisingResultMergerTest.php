<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Merchandising;

use iikiti\CMS\Search\Merchandising\SearchMerchandisingPlan;
use iikiti\CMS\Search\Merchandising\SearchMerchandisingResultMerger;
use iikiti\CMS\Search\Service\SearchHit;
use iikiti\CMS\Search\Service\SearchResult;
use PHPUnit\Framework\TestCase;

final class SearchMerchandisingResultMergerTest extends TestCase
{
	private SearchMerchandisingResultMerger $merger;

	protected function setUp(): void
	{
		$this->merger = new SearchMerchandisingResultMerger();
	}

	public function testInterleavesPinsAndComputesExactOrganicWindow(): void
	{
		$pins = [
			$this->makePin(1, 'page', 100),
			$this->makePin(3, 'page', 101),
		];

		$window = $this->merger->computeOrganicWindow(limit: 4, offset: 0, eligiblePins: $pins);
		self::assertSame(2, $window['organicLimit']);
		self::assertSame(0, $window['organicOffset']);
		self::assertFalse($window['discardOrganic']);

		$organic = new SearchResult(
			hits: [
				new SearchHit(1, 'page', 0.9),
				new SearchHit(2, 'page', 0.8),
			],
			total: 10,
			limit: 2,
			offset: 0,
		);

		$merged = $this->merger->merge(
			organicResult: $organic,
			plan: new SearchMerchandisingPlan('test', 'test'),
			eligiblePins: $pins,
			skippedPins: [],
			requestedLimit: 4,
			requestedOffset: 0,
			discardOrganic: false,
			includeDebug: true,
		);

		self::assertSame(12, $merged->total);
		self::assertSame([100, 1, 101, 2], array_map(static fn (SearchHit $h): int|string => $h->id, $merged->hits));
		self::assertNotNull($merged->merchandisingDebug);
	}

	public function testSetsDiscardOrganicWhenPageIsFullyPinned(): void
	{
		$pins = [
			$this->makePin(1, 'page', 100),
			$this->makePin(2, 'page', 101),
		];

		$window = $this->merger->computeOrganicWindow(limit: 2, offset: 0, eligiblePins: $pins);
		self::assertSame(1, $window['organicLimit']);
		self::assertTrue($window['discardOrganic']);

		$merged = $this->merger->merge(
			organicResult: new SearchResult(hits: [new SearchHit(999, 'page', 0.5)], total: 5, limit: 1, offset: 0),
			plan: new SearchMerchandisingPlan('test', 'test'),
			eligiblePins: $pins,
			skippedPins: [],
			requestedLimit: 2,
			requestedOffset: 0,
			discardOrganic: true,
			includeDebug: false,
		);

		self::assertSame(7, $merged->total);
		self::assertSame([100, 101], array_map(static fn (SearchHit $h): int|string => $h->id, $merged->hits));
		self::assertNull($merged->merchandisingDebug);
	}

	public function testClampsTailPinsSequentiallyAndUsesOverrideOrganicTotal(): void
	{
		$pins = [
			$this->makePin(25, 'page', 200),
			$this->makePin(30, 'page', 201),
		];

		// organicTotal is 3, so pins at 25 and 30 clamp to slots 3 and 4 (1-based positions 4 and 5).
		$slots = $this->merger->computeFinalPinSlots($pins, organicTotal: 3);
		self::assertSame(3, $slots[0]['slot']);
		self::assertSame(4, $slots[1]['slot']);

		// Simulating empty-page fallback where organicResult returned [] with total=0,
		// overrideOrganicTotal supplies the real organicTotal=3.
		$merged = $this->merger->merge(
			organicResult: new SearchResult(hits: [], total: 0, limit: 1, offset: 3),
			plan: new SearchMerchandisingPlan('test', 'test'),
			eligiblePins: $pins,
			skippedPins: [],
			requestedLimit: 5,
			requestedOffset: 3,
			discardOrganic: false,
			includeDebug: false,
			overrideOrganicTotal: 3,
		);

		self::assertSame(5, $merged->total);
		self::assertSame([200, 201], array_map(static fn (SearchHit $h): int|string => $h->id, $merged->hits));
	}

	/**
	 * @return array{position: int, objectType: string, objectId: int, ruleId: int, rulePriority: int, hit: SearchHit}
	 */
	private function makePin(int $position, string $type, int $id): array
	{
		return [
			'position' => $position,
			'objectType' => $type,
			'objectId' => $id,
			'ruleId' => 1,
			'rulePriority' => 10,
			'hit' => new SearchHit($id, $type, 0.0, ['_merchandising' => ['pinned' => true, 'ruleId' => 1, 'position' => $position]]),
		];
	}
}
