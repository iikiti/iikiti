<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Importers;

use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Service\HtmlToBlocksConverter;
use iikiti\Extension\Importers\Service\MarkdownToHtmlConverter;
use PHPUnit\Framework\TestCase;

final class ConvertersTest extends TestCase
{
	public function testMarkdownAndHtmlConvertToSanitizedStructuredBlocks(): void
	{
		$md = new MarkdownToHtmlConverter();
		$blocksConverter = new HtmlToBlocksConverter(new BlockTreeSanitizer(new RichTextSanitizer()));

		$source = "# Main Title\n\nHello **world** with `code`.\n\n![Hero](hero.png)\n\n- One\n- Two\n";
		$html = $md->convert($source);
		$tree = $blocksConverter->convert($html, ImportOptions::BODY_MODE_BLOCKS, ['hero.png' => 99]);

		self::assertArrayHasKey('main', $tree);
		$blocks = $tree['main'];
		self::assertCount(4, $blocks);

		// H1 clamped to H2 with plain text content.
		self::assertSame('heading', $blocks[0]['type']);
		self::assertSame('2', $blocks[0]['content']['level']);
		self::assertSame('Main Title', $blocks[0]['content']['text']);

		self::assertSame('text', $blocks[1]['type']);
		self::assertStringContainsString('<strong>world</strong>', (string) $blocks[1]['content']['content']);

		self::assertSame('image', $blocks[2]['type']);
		self::assertSame('asset', $blocks[2]['content']['source']['source']);
		self::assertSame(99, $blocks[2]['content']['source']['assetId']);

		self::assertSame('text', $blocks[3]['type']);
		self::assertStringContainsString('<ul>', (string) $blocks[3]['content']['content']);
	}

	public function testSingleTextModeAndGutenbergStrippingAndXssSanitization(): void
	{
		$blocksConverter = new HtmlToBlocksConverter(new BlockTreeSanitizer(new RichTextSanitizer()));
		$html = "<!-- wp:paragraph --><p>Safe</p><!-- /wp:paragraph --><script>alert(1)</script><img src=\"javascript:alert(1)\">";

		$tree = $blocksConverter->convert($html, ImportOptions::BODY_MODE_SINGLE_TEXT);
		self::assertCount(1, $tree['main']);
		$rendered = (string) $tree['main'][0]['content']['content'];
		self::assertStringNotContainsString('wp:paragraph', $rendered);
		self::assertStringNotContainsString('<script', $rendered);
		self::assertStringNotContainsString('javascript:', $rendered);
		self::assertStringContainsString('Safe', $rendered);
	}

	public function testMarkdownConverterDoesNotLoopOnEdgeCasePrefixesAndSanitizesSchemes(): void
	{
		$md = new MarkdownToHtmlConverter();
		$input = "#hashtag\n\n####### Seven hashes\n\n[Evil](javascript:alert(1))\n\n![Bad](data:text/html,xss)\n\n| A | B |\n| --- | --- |\n| 1 | 2 |\n\n```php\necho 1;\n```\n";
		$html = $md->convert($input);

		self::assertStringContainsString('#hashtag', $html);
		self::assertStringContainsString('####### Seven hashes', $html);
		self::assertStringNotContainsString('javascript:', $html);
		self::assertStringNotContainsString('data:text/html', $html);
		self::assertStringContainsString('<table><thead><tr><th>A</th><th>B</th></tr></thead>', $html);
		self::assertStringContainsString('<pre><code class="language-php">echo 1;</code></pre>', $html);
	}

	public function testHtmlConverterHandlesFigureAndFigcaption(): void
	{
		$blocksConverter = new HtmlToBlocksConverter(new BlockTreeSanitizer(new RichTextSanitizer()));
		$html = '<figure><img src="hero.png" alt="Hero"><figcaption>A caption</figcaption></figure>';
		$tree = $blocksConverter->convert($html, ImportOptions::BODY_MODE_BLOCKS, ['hero.png' => 42]);

		self::assertCount(1, $tree['main']);
		self::assertSame('image', $tree['main'][0]['type']);
		self::assertSame(42, $tree['main'][0]['content']['source']['assetId']);
		self::assertSame('A caption', $tree['main'][0]['content']['caption']);
	}
}
