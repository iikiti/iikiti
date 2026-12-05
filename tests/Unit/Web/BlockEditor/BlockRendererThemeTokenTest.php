<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\BlockEditor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\BlockType\CoreBlockTypeProvider;
use iikiti\CMS\Web\BlockEditor\CustomCssCompilerInterface;
use iikiti\CMS\Web\BlockEditor\Query\QueryExecutor;
use iikiti\CMS\Web\BlockEditor\Query\QueryFieldCatalog;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class BlockRendererThemeTokenTest extends TestCase
{
	private BlockRenderer $renderer;

	protected function setUp(): void
	{
		$registry = new BlockTypeRegistry([new CoreBlockTypeProvider()]);
		$twig = new Environment(new ArrayLoader([
			'blocks/container.twig' => '<div class="c" style="{{ style|raw }}">{{ children_html|raw }}</div>',
			'blocks/heading.twig' => '<h2 style="{{ style|raw }}">{{ content.text|default("") }}</h2>',
		]));
		$this->renderer = new BlockRenderer(
			$registry,
			$twig,
			new QueryExecutor([]),
			new QueryFieldCatalog($this->createStub(EntityManagerInterface::class)),
			$this->createStub(CustomCssCompilerInterface::class),
		);
	}

	public function testAllowsFlatFormaAndIkThemeTokensOnColorAndLengthProperties(): void
	{
		$tree = [[
			'id' => 'blk_tok1',
			'type' => 'container',
			'content' => [],
			'style' => [
				'base' => [
					'color' => 'var(--forma-text)',
					'backgroundColor' => 'var(--forma-surface)',
					'borderColor' => 'var(--ik-border)',
					'padding' => 'var(--forma-space-3)',
					'borderRadius' => 'var(--forma-radius)',
					'gap' => 'var(--ik-gap-2)',
				],
			],
			'children' => [],
		]];

		$html = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('color:var(--forma-text)', $html);
		self::assertStringContainsString('background-color:var(--forma-surface)', $html);
		self::assertStringContainsString('border-color:var(--ik-border)', $html);
		self::assertStringContainsString('padding:var(--forma-space-3)', $html);
		self::assertStringContainsString('border-radius:var(--forma-radius)', $html);
		self::assertStringContainsString('gap:var(--ik-gap-2)', $html);
	}

	public function testRejectsFallbacksNestedVarArbitraryPrefixesAndDisallowedProperties(): void
	{
		$tree = [[
			'id' => 'blk_tok2',
			'type' => 'container',
			'content' => [],
			'style' => [
				'base' => [
					'color' => 'var(--forma-text, red)',
					'backgroundColor' => 'var(--evil-token)',
					'borderColor' => 'var(--forma-a, var(--forma-b))',
					'padding' => 'calc(var(--forma-space-2) * 2)',
					'display' => 'var(--forma-display)',
					'boxShadow' => 'var(--forma-shadow)',
				],
			],
			'children' => [],
		]];

		$html = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));

		self::assertStringNotContainsString('var(--', $html);
	}
}
