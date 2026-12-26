<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Merchandising;

use iikiti\CMS\Search\Entity\SearchMerchandisingRule;
use iikiti\CMS\Search\Entity\SearchMerchandisingTarget;
use iikiti\CMS\Search\Enum\SearchMerchandisingMatchType;
use iikiti\CMS\Search\Enum\SearchMerchandisingTargetAction;
use iikiti\CMS\Search\Reference\SearchMerchandisingReferenceContributor;
use iikiti\CMS\Search\Repository\SearchMerchandisingRuleRepository;
use PHPUnit\Framework\TestCase;

final class SearchMerchandisingReferenceContributorTest extends TestCase
{
	public function testExtractsTargetAndBannerImageReferences(): void
	{
		$repo = $this->createStub(SearchMerchandisingRuleRepository::class);
		$contributor = new SearchMerchandisingReferenceContributor($repo);

		$rule = new SearchMerchandisingRule(1, 'Promo', SearchMerchandisingMatchType::Contains, 'sale');
		$rule->setBannerConfig([
			'title' => 'Banner',
			'imageAssetId' => 55,
		]);
		$rule->addTarget(new SearchMerchandisingTarget($rule, SearchMerchandisingTargetAction::Pin, 'page', 12, 1));
		$rule->addTarget(new SearchMerchandisingTarget($rule, SearchMerchandisingTargetAction::Boost, 'product', 34, null, 2.0));

		self::assertSame(
			[SearchMerchandisingRule::class, SearchMerchandisingTarget::class],
			$contributor->getSourceEntityClasses(),
		);

		$refs = $contributor->extractReferences(SearchMerchandisingReferenceContributor::SOURCE_TYPE, '1', 1, $rule);
		self::assertCount(3, $refs);
		self::assertSame('page', $refs[0]->targetType);
		self::assertSame('12', $refs[0]->targetId);
		self::assertSame('search_pin', $refs[0]->relationType);
		self::assertSame('product', $refs[1]->targetType);
		self::assertSame('34', $refs[1]->targetId);
		self::assertSame('search_boost', $refs[1]->relationType);
		self::assertSame('uploadeddigitalasset', $refs[2]->targetType);
		self::assertSame('55', $refs[2]->targetId);
		self::assertSame('search_banner_image', $refs[2]->relationType);
	}
}
