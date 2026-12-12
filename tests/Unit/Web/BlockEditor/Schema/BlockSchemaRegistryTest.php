<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\BlockEditor\Schema;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\BlockEditor\Schema\BlockSchemaContributorInterface;
use iikiti\CMS\Web\BlockEditor\Schema\BlockSchemaRegistry;
use iikiti\CMS\Web\BlockEditor\Schema\BlockStructuredDataCollector;
use PHPUnit\Framework\TestCase;

final class BlockSchemaRegistryTest extends TestCase
{
	public function testCollectsJsonLdPreRenderAndFiltersMicrodataAttributes(): void
	{
		$contributor = new class implements BlockSchemaContributorInterface {
			public function extractJsonLdNodes(array $node, ?Site $site, ?DbObject $object): array
			{
				if (($node['id'] ?? null) === 'blk-1') {
					return [
						['@type' => 'Dataset', '@id' => '#block-blk-1', 'name' => 'Public Data'],
						['@type' => 'Dataset', '@id' => '#block-blk-1', 'name' => 'Duplicate Ignored'],
					];
				}

				return [];
			}

			public function resolveMicrodataAttributes(array $node, ?Site $site, ?DbObject $object): array
			{
				return [
					'itemscope' => '',
					'itemtype' => 'https://schema.org/Dataset',
					'onclick' => 'alert(1)', // must be filtered out
				];
			}

			public function validateBlockSchema(array $node, ?Site $site): array
			{
				return [];
			}
		};

		$registry = new BlockSchemaRegistry([$contributor]);
		$collector = new BlockStructuredDataCollector();

		$regionTrees = [
			'main' => [
				[
					'id' => 'dyn-1',
					'type' => 'dynamic',
					'children' => [],
				],
			],
		];
		$dynamicBlocks = [
			'dyn-1' => [
				['id' => 'blk-1', 'type' => 'text', 'content' => ['content' => '<p>Hi</p>']],
			],
		];

		$registry->collectFromRegionTrees($regionTrees, null, null, $collector, $dynamicBlocks);
		$nodes = $collector->all();
		self::assertCount(1, $nodes);
		self::assertSame('Public Data', $nodes[0]['name']);

		$attrs = $registry->resolveMicrodataAttributes(['id' => 'blk-1'], null, null);
		self::assertSame(['itemscope' => '', 'itemtype' => 'https://schema.org/Dataset'], $attrs);

		$collector->reset();
		self::assertSame([], $collector->all());
	}
}
