<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\RelatedContent;

use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\Fragment\FragmentContext;
use iikiti\Extension\RelatedContent\Fragment\RelatedContentFragmentProvider;
use PHPUnit\Framework\TestCase;

final class RelatedContentFragmentProviderTest extends TestCase
{
	public function testCacheTagFormatMatchesCorePattern(): void
	{
		$tag = 'related_content.object.42';
		self::assertSame(1, preg_match(CacheTag::TAG_PATTERN, $tag));
	}

	public function testInvalidLegacyColonTagIsRejectedByCorePattern(): void
	{
		$badTag = 'related-content:object:42';
		self::assertSame(0, preg_match(CacheTag::TAG_PATTERN, $badTag));
	}
}
