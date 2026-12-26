<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Merchandising;

use iikiti\CMS\Search\Merchandising\SearchQueryRewriter;
use PHPUnit\Framework\TestCase;

final class SearchQueryRewriterTest extends TestCase
{
	private SearchQueryRewriter $rewriter;

	protected function setUp(): void
	{
		$this->rewriter = new SearchQueryRewriter();
	}

	public function testAppliesTypoOverrideSinglePassLongestMatchFirst(): void
	{
		$synonyms = [
			['id' => 1, 'siteId' => 0, 'type' => 'typo_override', 'sourceTerm' => 'laptp', 'terms' => ['laptop']],
			['id' => 2, 'siteId' => 1, 'type' => 'typo_override', 'sourceTerm' => 'laptp', 'terms' => ['notebook']],
			['id' => 3, 'siteId' => 1, 'type' => 'typo_override', 'sourceTerm' => 'notebook', 'terms' => ['should-not-recurse']],
		];

		$result = $this->rewriter->rewrite('gaming laptp', $synonyms);

		self::assertTrue($result['queryRewritten']);
		self::assertSame('gaming notebook', $result['effectiveQuery']);
		self::assertCount(1, $result['appliedRewrites']);
		self::assertSame(2, $result['appliedRewrites'][0]['synonymId']);
	}

	public function testExpandsEquivalentAndOneWaySynonyms(): void
	{
		$synonyms = [
			['id' => 10, 'siteId' => 1, 'type' => 'equivalent', 'sourceTerm' => null, 'terms' => ['laptop', 'notebook', 'ultrabook']],
			['id' => 11, 'siteId' => 1, 'type' => 'one_way', 'sourceTerm' => 'tablet', 'terms' => ['ipad', 'galaxy tab']],
		];

		$result = $this->rewriter->rewrite('laptop tablet', $synonyms);

		self::assertFalse($result['queryRewritten']);
		self::assertCount(2, $result['synonymTokenGroups']);
		self::assertSame(['laptop', 'notebook', 'ultrabook'], $result['synonymTokenGroups'][0]);
		self::assertSame(['tablet', 'ipad', 'galaxy tab'], $result['synonymTokenGroups'][1]);
		self::assertSame('laptop tablet ipad galaxy tab', $result['semanticQuery']);
	}

	public function testSkipsSynonymExpansionForWebsearchOperators(): void
	{
		$synonyms = [
			['id' => 1, 'siteId' => 1, 'type' => 'equivalent', 'sourceTerm' => null, 'terms' => ['laptop', 'notebook']],
		];

		$result = $this->rewriter->rewrite('"gaming laptop" -refurbished', $synonyms, 'websearch_to_tsquery');

		self::assertSame([], $result['synonymTokenGroups']);
	}

	public function testBoundsTokenGroupsAndAlternatives(): void
	{
		$manyTerms = array_map(static fn (int $i): string => 'alt'.$i, range(1, 15));
		$synonyms = [
			['id' => 1, 'siteId' => 1, 'type' => 'one_way', 'sourceTerm' => 'item', 'terms' => $manyTerms],
		];

		$query = implode(' ', array_fill(0, 14, 'item'));
		$result = $this->rewriter->rewrite($query, $synonyms);

		// 10 expanded groups + 1 final unexpanded group preserving trailing tokens.
		self::assertCount(SearchQueryRewriter::MAX_TOKEN_GROUPS + 1, $result['synonymTokenGroups']);
		self::assertCount(SearchQueryRewriter::MAX_GROUP_ALTERNATIVES, $result['synonymTokenGroups'][0]);
		self::assertSame(['item item item item'], $result['synonymTokenGroups'][10]);
	}

	public function testTypoOverrideRespectsAlphanumericWordBoundaries(): void
	{
		$synonyms = [
			['id' => 1, 'siteId' => 1, 'type' => 'typo_override', 'sourceTerm' => 'x', 'terms' => ['times']],
		];

		$insideToken = $this->rewriter->rewrite('size 10x20', $synonyms);
		self::assertFalse($insideToken['queryRewritten']);
		self::assertSame('size 10x20', $insideToken['effectiveQuery']);

		$standalone = $this->rewriter->rewrite('a x b', $synonyms);
		self::assertTrue($standalone['queryRewritten']);
		self::assertSame('a times b', $standalone['effectiveQuery']);
	}
}
