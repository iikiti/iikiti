<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\RelatedContent;

use iikiti\Extension\RelatedContent\Contract\RelatedCandidate;
use iikiti\Extension\RelatedContent\Contract\RelatedItemsProviderInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedQuery;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use PHPUnit\Framework\TestCase;

final class RelatedContractValueTest extends TestCase
{
	public function testRelationKindTryFromInputNormalizesCaseAndWhitespace(): void
	{
		self::assertSame(RelationKind::Related, RelationKind::tryFromInput(' RELATED '));
		self::assertSame(RelationKind::GoesWith, RelationKind::tryFromInput('goes_with'));
		self::assertNull(RelationKind::tryFromInput('invalid'));
		self::assertNull(RelationKind::tryFromInput(null));
	}

	public function testRelatedCandidateRoundTripCacheArray(): void
	{
		$candidate = new RelatedCandidate(42, 'Product', 'vector', 0.87);
		$arr = $candidate->toCacheArray();
		$restored = RelatedCandidate::fromCacheArray($arr);

		self::assertNotNull($restored);
		self::assertSame(42, $restored->objectId);
		self::assertSame('product', $restored->objectType);
		self::assertSame('vector', $restored->source);
		self::assertSame(0.87, $restored->score);
	}

	public function testRelatedCandidateRejectsInvalidCacheArrays(): void
	{
		self::assertNull(RelatedCandidate::fromCacheArray(null));
		self::assertNull(RelatedCandidate::fromCacheArray(['id' => 0, 'type' => 'page', 'source' => 'curated']));
		self::assertNull(RelatedCandidate::fromCacheArray(['id' => 1, 'type' => '', 'source' => 'curated']));
		self::assertNull(RelatedCandidate::fromCacheArray(['id' => 1, 'type' => 'page', 'source' => 'curated', 'score' => 'bad']));
	}
}
