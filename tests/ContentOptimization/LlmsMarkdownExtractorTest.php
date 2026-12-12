<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ContentOptimization;

use iikiti\Extension\ContentOptimization\Service\LlmsMarkdownExtractor;
use PHPUnit\Framework\TestCase;

final class LlmsMarkdownExtractorTest extends TestCase
{
	public function testUnwrapsLocalizedValuesWithLocalePreferenceAndFallback(): void
	{
		$extractor = new LlmsMarkdownExtractor();
		$localized = [
			'_localized' => true,
			'translations' => [
				'en' => 'English Title',
				'fr-CA' => 'Titre Canadien',
			],
		];

		self::assertSame('Titre Canadien', $extractor->unwrapLocalizedValue($localized, 'fr_CA'));
		self::assertSame('English Title', $extractor->unwrapLocalizedValue($localized, 'de'));
		self::assertSame('Segmented text', $extractor->unwrapLocalizedValue([
			'segments' => [['text' => 'Segmented '], ['text' => 'text']],
		]));
	}

	public function testEscapesInlineMarkdownCharactersAndControls(): void
	{
		$extractor = new LlmsMarkdownExtractor();

		self::assertSame(
			'Hello \\[World\\] \\(test\\) \\#1',
			$extractor->escapeInline("Hello [World]\n(test)\x07 #1"),
		);
	}

	public function testExtractsMarkdownFromDynamicBlocksAndStripsScripts(): void
	{
		$extractor = new LlmsMarkdownExtractor();
		$blocks = [
			[
				'type' => 'heading',
				'props' => ['level' => 2, 'text' => 'Overview'],
			],
			[
				'type' => 'paragraph',
				'props' => ['content' => '<p>Welcome to <strong>iikiti</strong>!<script>alert(1)</script></p>'],
			],
			[
				'type' => 'quote',
				'props' => ['text' => 'Fast & secure.'],
			],
		];

		$markdown = $extractor->extractFromBlocks($blocks);

		self::assertStringContainsString('### Overview', $markdown);
		self::assertStringContainsString('Welcome to iikiti!', $markdown);
		self::assertStringNotContainsString('alert(1)', $markdown);
		self::assertStringContainsString('> Fast & secure.', $markdown);
	}

	public function testStripsEntityEncodedHtmlAndScripts(): void
	{
		$extractor = new LlmsMarkdownExtractor();
		$blocks = [
			[
				'type' => 'paragraph',
				'props' => ['content' => 'Safe &lt;script&gt;alert(2)&lt;/script&gt;&lt;img src=x onerror=alert(3)&gt; text'],
			],
		];

		$markdown = $extractor->extractFromBlocks($blocks);

		self::assertSame('Safe text', $markdown);
	}

	public function testTruncatesAtByteBudgetOnUtf8Boundary(): void
	{
		$extractor = new LlmsMarkdownExtractor();
		$blocks = [['type' => 'paragraph', 'props' => ['text' => str_repeat('é', 100)]]];

		$markdown = $extractor->extractFromBlocks($blocks, null, null, 30);

		self::assertLessThanOrEqual(30, strlen($markdown));
		self::assertTrue(str_ends_with($markdown, '…'));
		self::assertSame(1, preg_match('//u', $markdown));
	}

	public function testExtractsAllowlistedEntryPropertiesOnly(): void
	{
		$extractor = new LlmsMarkdownExtractor();
		$md = $extractor->extractFromEntryProperties(
			['summary' => 'Public summary', 'internal_secret' => 'do-not-leak'],
			['summary' => 'Summary'],
		);

		self::assertSame('**Summary:** Public summary', $md);
		self::assertStringNotContainsString('do-not-leak', $md);
	}
}
