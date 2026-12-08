<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\Release;

use iikiti\CMS\Content\Release\Adapter\ReleaseItemAdapterInterface;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemAdapterRegistry;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemConflict;
use iikiti\CMS\Content\Release\ReleaseConflictDetector;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Content\ContentReleaseItemRepository;
use PHPUnit\Framework\TestCase;

final class ReleaseConflictDetectorTest extends TestCase
{
	public function testFlagsUnavailableAdapterAndFiltersBlockingConflicts(): void
	{
		$unavailableAdapter = $this->createStub(ReleaseItemAdapterInterface::class);
		$unavailableAdapter->method('getAdapterKey')->willReturn('redirect_rule');
		$unavailableAdapter->method('getSupportedTargetTypes')->willReturn(['redirect_rule']);
		$unavailableAdapter->method('isAvailableForSite')->willReturn(false);

		$registry = new ReleaseItemAdapterRegistry([$unavailableAdapter]);
		$itemRepo = $this->createStub(ContentReleaseItemRepository::class);
		$detector = new ReleaseConflictDetector($itemRepo, $registry);

		$site = new Site();
		$item = new ContentReleaseItem(1, 7, 'redirect_rule', 'redirect_rule', 5, ContentReleaseItem::OP_ENABLE);

		$conflicts = $detector->detectForItems([$item], $site);
		self::assertCount(1, $conflicts);
		self::assertSame(ReleaseItemConflict::CODE_ADAPTER_UNAVAILABLE, $conflicts[0]->code);
		self::assertTrue($conflicts[0]->blocking);
		self::assertCount(1, $detector->blockingOnly($conflicts));
	}
}
