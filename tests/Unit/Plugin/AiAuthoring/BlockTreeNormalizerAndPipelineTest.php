<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\AiAuthoring;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\BlockType\CoreBlockTypeProvider;
use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\Extension\AiAuthoring\Exception\AiLayoutValidationException;
use iikiti\Extension\AiAuthoring\Pipeline\BlockTreeNormalizer;
use iikiti\Extension\AiAuthoring\Pipeline\BlockTreeValidationPipeline;
use iikiti\Extension\AiAuthoring\Prompt\BlockSchemaCatalogBuilder;
use iikiti\Extension\AiAuthoring\Prompt\ThemeTokenCatalogBuilder;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use PHPUnit\Framework\TestCase;

final class BlockTreeNormalizerAndPipelineTest extends TestCase
{
	private BlockTreeNormalizer $normalizer;
	private BlockTreeValidationPipeline $pipeline;
	private AiAuthoringConfig $config;

	protected function setUp(): void
	{
		$registry = new BlockTypeRegistry([new CoreBlockTypeProvider()]);
		$this->normalizer = new BlockTreeNormalizer($registry);
		$this->pipeline = new BlockTreeValidationPipeline(
			treeValidators: [],
			contextValidators: [],
			treeSanitizer: new BlockTreeSanitizer(new RichTextSanitizer()),
		);
		$this->config = new AiAuthoringConfig(enabled: true, maxBlocksPerGeneration: 20, maxTreeDepth: 5);
	}

	public function testNormalizesValidTreeAndStripsExternalImageUrl(): void
	{
		$result = $this->normalizer->normalize([
			'summary' => 'Hero section',
			'nodes' => [[
				'type' => 'container',
				'content' => ['unknownKey' => 'drop'],
				'style' => ['base' => ['padding' => 'var(--forma-space-3)']],
				'children' => [
					[
						'type' => 'heading',
						'content' => ['level' => '2', 'text' => 'Welcome'],
						'children' => [
							['type' => 'inline_text', 'content' => ['text' => 'Now', 'tag' => 'strong']],
						],
					],
					[
						'type' => 'image',
						'content' => [
							'source' => ['source' => 'external', 'url' => 'https://evil.example/tracker.png'],
							'alt' => 'Team collaboration',
						],
					],
				],
			]],
		], null, $this->config, atRegionRoot: true);

		self::assertSame('Hero section', $result->summary);
		self::assertCount(1, $result->nodes);
		self::assertStringStartsWith('blk_', $result->nodes[0]['id']);
		self::assertSame('', $result->nodes[0]['children'][1]['content']['source']['url']);
		self::assertSame('Team collaboration', $result->nodes[0]['children'][1]['content']['alt']);
		self::assertNotEmpty($result->warnings);
	}

	public function testRejectsNonContainerAtRegionRoot(): void
	{
		$this->expectException(AiLayoutValidationException::class);
		$this->normalizer->normalize([
			'nodes' => [['type' => 'heading', 'content' => ['text' => 'Nope']]],
		], null, $this->config, atRegionRoot: true);
	}

	public function testPipelineSanitizesXssInTextBlocks(): void
	{
		$tree = [
			'main' => [[
				'id' => 'blk_c1',
				'type' => 'container',
				'content' => [],
				'style' => ['base' => []],
				'element' => [],
				'children' => [[
					'id' => 'blk_t1',
					'type' => 'text',
					'content' => ['content' => '<p>Hello</p><script>alert(1)</script>'],
					'style' => ['base' => []],
					'element' => [],
					'children' => [],
				]],
			]],
		];

		$sanitized = $this->pipeline->validateAndSanitize($tree, 'object', 1, 1);
		self::assertStringNotContainsString('<script>', $sanitized['main'][0]['children'][0]['content']['content']);
		self::assertStringContainsString('<p>Hello</p>', $sanitized['main'][0]['children'][0]['content']['content']);
	}

	public function testCatalogBuildersDiscoverCoreSchemasAndFormaTokens(): void
	{
		$registry = new BlockTypeRegistry([new CoreBlockTypeProvider()]);
		$schemaBuilder = new BlockSchemaCatalogBuilder($registry);
		$pageSchemas = $schemaBuilder->build(null, 'object');
		$types = array_column($pageSchemas, 'type');

		self::assertContains('container', $types);
		self::assertContains('heading', $types);
		self::assertNotContains('dynamic', $types);

		$tokenBuilder = new ThemeTokenCatalogBuilder('/srv/www/jim/iikiti');
		$tokens = $tokenBuilder->build();
		self::assertContains('var(--forma-text)', $tokens['colors']);
		self::assertContains('var(--forma-space-3)', $tokens['spacing']);
	}
}
