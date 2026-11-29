<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use iikiti\Extension\SemanticSearch\Indexing\TextChunker;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use PHPUnit\Framework\TestCase;

final class TextChunkerTest extends TestCase
{
	public function testSplitsLongTextWithOverlapAndRespectsMaxChunks(): void
	{
		$chunker = new TextChunker();
		$paragraph1 = str_repeat('Refund policy allows returns within thirty days. ', 12);
		$paragraph2 = str_repeat('Shipping costs are reimbursed for defective items. ', 12);
		$text = $paragraph1."\n\n".$paragraph2;

		$chunks = $chunker->chunk($text, maxChars: 350, overlapChars: 50, maxChunks: 4);

		self::assertGreaterThan(1, count($chunks));
		self::assertLessThanOrEqual(4, count($chunks));
		foreach ($chunks as $expectedIndex => $chunk) {
			self::assertSame($expectedIndex, $chunk['index']);
			self::assertNotSame('', $chunk['text']);
			self::assertLessThanOrEqual(280, mb_strlen($chunk['excerpt'], 'UTF-8'));
		}
	}

	public function testContentHashChangesWhenChunkConfigOrTextChanges(): void
	{
		$chunker = new TextChunker();
		$configA = new SemanticSearchConfig(chunkMaxChars: 1500, chunkOverlapChars: 200);
		$configB = new SemanticSearchConfig(chunkMaxChars: 1000, chunkOverlapChars: 200);

		self::assertSame(
			$chunker->computeContentHash('hello world', $configA),
			$chunker->computeContentHash('hello world', $configA),
		);
		self::assertNotSame(
			$chunker->computeContentHash('hello world', $configA),
			$chunker->computeContentHash('hello world', $configB),
		);
		self::assertNotSame(
			$chunker->computeContentHash('hello world', $configA),
			$chunker->computeContentHash('hello universe', $configA),
		);
	}

	public function testHandlesMultibyteUtf8ScrubbingAndLargeOverlapWithoutOneCharStalling(): void
	{
		$chunker = new TextChunker();
		$text = "Résumé 日本語テスト 🚀 ".str_repeat('Policy update paragraph with UTF-8 content. ', 20)."\xFF\xFE";

		$chunks = $chunker->chunk($text, maxChars: 300, overlapChars: 250, maxChunks: 20);

		self::assertGreaterThan(1, count($chunks));
		self::assertLessThan(10, count($chunks));
		foreach ($chunks as $chunk) {
			self::assertTrue(mb_check_encoding($chunk['text'], 'UTF-8'));
			self::assertNotSame('', json_encode($chunk['text'], JSON_THROW_ON_ERROR));
		}
	}
}
