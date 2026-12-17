<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\BlockEditor\Render;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\BlockType\CoreBlockTypeProvider;
use iikiti\CMS\Web\BlockEditor\CustomCssCompilerInterface;
use iikiti\CMS\Web\BlockEditor\Query\QueryExecutor;
use iikiti\CMS\Web\BlockEditor\Query\QueryFieldCatalog;
use iikiti\CMS\Web\BlockEditor\Render\BlockChildGateInterface;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;
use iikiti\CMS\Web\BlockEditor\Render\WidgetFragmentPlanner;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class BlockChildGateTest extends TestCase
{
	public function testWidgetFragmentPlannerDoesNotSplitChildrenInsideGatedContainer(): void
	{
		$gate = new class implements BlockChildGateInterface {
			public function supports(string $blockType): bool
			{
				return 'container' === $blockType;
			}

			public function allowsChildren(array $node, array $content, BlockRenderContext $context): bool
			{
				return false;
			}
		};

		$planner = new WidgetFragmentPlanner(
			new BlockTypeRegistry([new CoreBlockTypeProvider()]),
			str_repeat('b', 32),
			[$gate],
		);

		$tree = [[
			'id' => 'paywall-container',
			'type' => 'container',
			'children' => [
				['id' => 'secret-child', 'type' => 'text', 'renderMode' => 'always'],
			],
		]];

		$plan = $planner->plan(
			[['kind' => 'region', 'id' => 'main', 'role' => 'main', 'tree' => $tree]],
			new BlockRenderContext(editorMode: false),
			str_repeat('a', 64),
			10,
		);

		$ids = [];
		foreach ($plan->descriptors() as $descriptor) {
			$entry = $plan->entry($descriptor['id']);
			if (null !== $entry) {
				$ids[] = (string) ($entry['node']['id'] ?? '');
			}
		}
		self::assertNotContains('secret-child', $ids);
	}

	public function testBlockRendererSkipsChildrenWhenGateDeniesAndRendersWhenAllowedOrInEditor(): void
	{
		$twig = new Environment(new ArrayLoader([
			'blocks/container.twig' => '{% if gate_allowed is defined and not gate_allowed %}<div class="locked">Locked</div>{% else %}{{ children_html|raw }}{% endif %}',
			'blocks/text.twig' => '<p>{{ content.content|default("") }}</p>',
		]));

		$registry = new BlockTypeRegistry([new CoreBlockTypeProvider()]);
		$makeGate = static fn (bool $allow): BlockChildGateInterface => new class($allow) implements BlockChildGateInterface {
			public function __construct(private readonly bool $allow)
			{
			}

			public function supports(string $blockType): bool
			{
				return 'container' === $blockType;
			}

			public function allowsChildren(array $node, array $content, BlockRenderContext $context): bool
			{
				return $this->allow;
			}
		};

		$tree = [[
			'id' => 'c1',
			'type' => 'container',
			'children' => [
				['id' => 't1', 'type' => 'text', 'content' => ['content' => 'Secret Member Content']],
			],
		]];

		$cssCompiler = self::createStub(CustomCssCompilerInterface::class);

		$fieldCatalog = new QueryFieldCatalog(self::createStub(EntityManagerInterface::class));
		$deniedRenderer = new BlockRenderer(
			$registry,
			$twig,
			new QueryExecutor([]),
			$fieldCatalog,
			$cssCompiler,
			childGates: [$makeGate(false)],
		);

		$deniedHtml = $deniedRenderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));
		self::assertStringContainsString('Locked', $deniedHtml);
		self::assertStringNotContainsString('Secret Member Content', $deniedHtml);

		$editorHtml = $deniedRenderer->renderRegionTree($tree, new BlockRenderContext(editorMode: true));
		self::assertStringContainsString('Secret Member Content', $editorHtml);

		$allowedRenderer = new BlockRenderer(
			$registry,
			$twig,
			new QueryExecutor([]),
			$fieldCatalog,
			$cssCompiler,
			childGates: [$makeGate(true)],
		);
		$allowedHtml = $allowedRenderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));
		self::assertStringContainsString('Secret Member Content', $allowedHtml);
	}
}
