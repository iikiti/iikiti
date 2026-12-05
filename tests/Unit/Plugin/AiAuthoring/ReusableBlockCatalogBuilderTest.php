<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\AiAuthoring;

use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\ReusableBlockUsage;
use iikiti\CMS\Repository\Object\ReusableBlockRepository;
use iikiti\CMS\Repository\ReusableBlockUsageRepository;
use iikiti\Extension\AiAuthoring\Prompt\ReusableBlockCatalogBuilder;
use PHPUnit\Framework\TestCase;

final class ReusableBlockCatalogBuilderTest extends TestCase
{
	public function testExcludesSelfAndTransitiveAncestorsWhenEditingReusableBlock(): void
	{
		// Graph: A (10) -> B (20) -> C (30). Editing C (30) must exclude 30, 20, and 10, keeping D (40).
		$blockA = $this->makeBlock(10, 'Header A');
		$blockB = $this->makeBlock(20, 'Banner B');
		$blockC = $this->makeBlock(30, 'Button C');
		$blockD = $this->makeBlock(40, 'Footer D');

		$repo = $this->createStub(ReusableBlockRepository::class);
		$repo->method('findAvailableForSite')->willReturn([$blockA, $blockB, $blockC, $blockD]);

		$usageBusesC = new ReusableBlockUsage(30, 'reusable_block', 20, 1, false, 'main.0');
		$usageAusesB = new ReusableBlockUsage(20, 'reusable_block', 10, 1, false, 'main.0');
		$usagePageUsesC = new ReusableBlockUsage(30, 'object', 99, 1, false, 'main.0');

		$usageRepo = $this->createStub(ReusableBlockUsageRepository::class);
		$usageRepo->method('findByReusableBlockId')->willReturnCallback(
			static fn (int $id): array => match ($id) {
				30 => [$usageBusesC, $usagePageUsesC],
				20 => [$usageAusesB],
				default => [],
			},
		);

		$builder = new ReusableBlockCatalogBuilder($repo, $usageRepo);
		$catalog = $builder->build(siteId: 1, contextType: 'reusable_block', contextId: 30);

		self::assertCount(1, $catalog);
		self::assertSame(40, $catalog[0]['id']);
		self::assertSame('Footer D', $catalog[0]['title']);
	}

	private function makeBlock(int $id, string $title): ReusableBlock
	{
		$block = new ReusableBlock();
		$ref = new \ReflectionProperty($block, 'id');
		$ref->setValue($block, $id);
		$block->setTitle($title);
		$block->setKind(ReusableBlock::KIND_SYNCED);
		$block->setRootType('container');

		return $block;
	}
}
