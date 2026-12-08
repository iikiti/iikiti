<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\Release;

use iikiti\CMS\Content\Release\Preview\ReleasePreviewOverlayBag;
use PHPUnit\Framework\TestCase;

final class ReleasePreviewOverlayBagTest extends TestCase
{
	public function testIncludeExcludeAndAssetVisibilityPrecedence(): void
	{
		$bag = new ReleasePreviewOverlayBag();
		$bag->includeObjectId(10);
		$bag->includeObjectId(20);
		$bag->excludeObjectId(20);

		self::assertSame([10], $bag->getIncludeObjectIds());
		self::assertSame([20], $bag->getExcludeObjectIds());
		self::assertTrue($bag->isObjectIncluded(10));
		self::assertTrue($bag->isObjectExcluded(20));

		$bag->setDigitalAssetVisible(99, true);
		self::assertTrue($bag->getDigitalAssetVisibility(99));
		self::assertNull($bag->getDigitalAssetVisibility(100));
	}
}
