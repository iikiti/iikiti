<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Fonts;

use iikiti\Extension\Fonts\Entity\FontFamily;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;
use iikiti\Extension\Fonts\Service\FontStylesheetCompiler;
use iikiti\Extension\Fonts\Service\PageFontUsageAnalyzer;
use iikiti\Extension\Fonts\Service\PageGlyphSubsetter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class PageFontUsageAnalyzerTest extends TestCase
{
	private string $outputDir;

	protected function setUp(): void
	{
		$this->outputDir = sys_get_temp_dir().'/iikiti-font-analyzer-'.bin2hex(random_bytes(4));
	}

	protected function tearDown(): void
	{
		if (is_dir($this->outputDir)) {
			foreach (glob($this->outputDir.'/*') ?: [] as $file) {
				@unlink($file);
			}
			@rmdir($this->outputDir);
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function sampleFamilies(): array
	{
		return [
			[
				'id' => 1,
				'familyName' => 'Inter',
				'fontDisplay' => 'swap',
				'subsetMode' => FontFamily::SUBSET_UNICODE_RANGE,
				'variants' => [
					[
						'id' => 'v1',
						'weight' => '400',
						'style' => 'normal',
						'stretch' => '100%',
						'isVariable' => false,
						'preload' => true,
						'fullToken' => str_repeat('a', 64),
						'subsets' => [
							['name' => 'latin', 'unicodeRange' => 'U+0000-00FF', 'token' => str_repeat('1', 64), 'bytes' => 1000, 'glyphCount' => 100],
						],
					],
					[
						'id' => 'v2',
						'weight' => '700',
						'style' => 'normal',
						'stretch' => '100%',
						'isVariable' => false,
						'preload' => true,
						'fullToken' => str_repeat('b', 64),
						'subsets' => [
							['name' => 'latin', 'unicodeRange' => 'U+0000-00FF', 'token' => str_repeat('2', 64), 'bytes' => 1000, 'glyphCount' => 100],
						],
					],
					[
						'id' => 'v3',
						'weight' => '400',
						'style' => 'italic',
						'stretch' => '100%',
						'isVariable' => false,
						'preload' => true,
						'fullToken' => str_repeat('c', 64),
						'subsets' => [
							['name' => 'latin', 'unicodeRange' => 'U+0000-00FF', 'token' => str_repeat('3', 64), 'bytes' => 1000, 'glyphCount' => 100],
						],
					],
				],
			],
		];
	}

	private function createAnalyzer(): PageFontUsageAnalyzer
	{
		$repo = $this->createStub(FontFamilyRepository::class);
		$repo->method('getEffectiveSnapshotsForSite')->willReturn($this->sampleFamilies());

		return new PageFontUsageAnalyzer(
			$repo,
			new FontStylesheetCompiler(outputDirOverride: $this->outputDir),
			new PageGlyphSubsetter(),
		);
	}

	public function testUnusedFontsEmitNull(): void
	{
		$analyzer = $this->createAnalyzer();
		$html = $analyzer->renderHeadHtml(Request::create('/'), null, false, ['region_trees' => []], static fn (): string => '<p>Plain</p>');

		self::assertNull($html);
	}

	public function testBlockUsedFontEmCappedPreloadsAndHashedStylesheet(): void
	{
		$analyzer = $this->createAnalyzer();
		$state = [
			'region_trees' => [
				'main' => [
					['type' => 'heading', 'style' => ['base' => ['fontFamily' => "'Inter', sans-serif", 'fontWeight' => '400']]],
				],
			],
		];

		$html = $analyzer->renderHeadHtml(Request::create('/'), null, false, $state, static fn (): string => '<p>Hello</p>');
		self::assertIsString($html);
		self::assertSame(2, substr_count($html, 'rel="preload"'));
		self::assertMatchesRegularExpression('~href="/build/fonts/f\.[0-9a-f]{16}\.css"~', $html);
	}

	public function testDesignTokenFontsTriggerLoading(): void
	{
		$analyzer = $this->createAnalyzer();
		$state = [
			'region_trees' => [],
			'design_token_fonts' => ['Inter'],
		];

		$html = $analyzer->renderHeadHtml(Request::create('/'), null, false, $state, null);
		self::assertIsString($html);
		self::assertStringContainsString('rel="stylesheet"', $html);
		self::assertStringContainsString('/plugin-assets/iikiti-fonts/f/'.str_repeat('1', 64).'.woff2', $html);
	}

	public function testCollectsDynamicBlocksAndMultipleCustomCssFontFamilies(): void
	{
		$analyzer = $this->createAnalyzer();
		$renderContext = new \stdClass();
		$renderContext->dynamicBlocks = [
			'main' => [['type' => 'text', 'style' => ['base' => ['fontFamily' => "'Inter', sans-serif"]]]],
		];
		$renderContext->prefetchedSyncedComponents = [
			['id' => 7, 'title' => 'Hero CTA', 'nodes' => [['type' => 'heading', 'style' => ['base' => ['fontFamily' => "'Synced Serif', serif"]]]]],
		];
		$usage = $analyzer->collectUsage(['render_context' => $renderContext]);
		self::assertArrayHasKey('inter', $usage);
		self::assertArrayHasKey('synced serif', $usage);

		$customCss = new class {
			/** @return list<array{css:string}> */
			public function fragments(bool $editorMode): array
			{
				return [['css' => "h1{font-family:'Alpha';} p{font-family:'Beta';}"]];
			}
		};
		$cssUsage = $analyzer->collectUsage(['custom_css' => $customCss]);
		self::assertArrayHasKey('alpha', $cssUsage);
		self::assertArrayHasKey('beta', $cssUsage);
	}
}
