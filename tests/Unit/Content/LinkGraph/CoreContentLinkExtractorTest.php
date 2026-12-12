<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\LinkGraph;

use iikiti\CMS\Content\LinkGraph\CoreContentLinkExtractor;
use iikiti\CMS\Content\LinkGraph\ExtractedLink;
use PHPUnit\Framework\TestCase;

final class CoreContentLinkExtractorTest extends TestCase
{
	public function testExtractsInternalAndExternalLinksWithAnchorText(): void
	{
		$extractor = new CoreContentLinkExtractor();
		$tree = [
			'main' => [
				[
					'id' => 't1',
					'type' => 'text',
					'content' => [
						'content' => '<p>Read our <a href="/about-us">About   Us</a> or <a href="https://example.com/pricing">Pricing</a> and <a href="https://external.org/docs">External</a>.</p>',
					],
				],
			],
		];

		$links = $extractor->extractFromBlockTree('page', 10, 'Home', '/', $tree, ['example.com']);
		self::assertCount(3, $links);

		self::assertSame('/about-us', $links[0]->url);
		self::assertSame(ExtractedLink::SCOPE_INTERNAL, $links[0]->scope);
		self::assertSame('About Us', $links[0]->anchorText);

		self::assertSame('/pricing', $links[1]->url);
		self::assertSame(ExtractedLink::SCOPE_INTERNAL, $links[1]->scope);
		self::assertSame('Pricing', $links[1]->anchorText);

		self::assertSame('https://external.org/docs', $links[2]->url);
		self::assertSame(ExtractedLink::SCOPE_EXTERNAL, $links[2]->scope);
		self::assertSame('External', $links[2]->anchorText);
	}
}
