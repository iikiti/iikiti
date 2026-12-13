<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ContentHealth;

use iikiti\Extension\ContentHealth\Entity\ContentHealthBrokenLink;
use iikiti\Extension\ContentHealth\Service\ContentLinkExtractor;
use PHPUnit\Framework\TestCase;

final class ContentLinkExtractorTest extends TestCase
{
	public function testClassifiesInternalExternalSameSiteAndSkipsMailtoTelFragment(): void
	{
		$extractor = new ContentLinkExtractor();
		$tree = [
			'main' => [
				[
					'id' => 't1',
					'type' => 'text',
					'content' => [
						'content' => '<p><a href="/about">About</a> <a href="https://mysite.test/contact">Contact</a> <a href="https://external.example/docs">Docs</a> <a href="mailto:a@b.com">Mail</a> <a href="tel:123">Tel</a> <a href="#top">Top</a></p>',
					],
				],
				[
					'id' => 'i1',
					'type' => 'image',
					'content' => ['link' => '/promo'],
				],
			],
		];

		$links = $extractor->extractFromBlockTree('page', 10, 'Home', '/', $tree, ['mysite.test']);
		self::assertCount(4, $links);
		self::assertSame(ContentHealthBrokenLink::SCOPE_INTERNAL, $links[0]->scope);
		self::assertSame('/about', $links[0]->targetUrl);
		self::assertSame(ContentHealthBrokenLink::SCOPE_INTERNAL, $links[1]->scope);
		self::assertSame('/contact', $links[1]->targetUrl);
		self::assertSame(ContentHealthBrokenLink::SCOPE_EXTERNAL, $links[2]->scope);
		self::assertSame('https://external.example/docs', $links[2]->targetUrl);
		self::assertSame('/promo', $links[3]->targetUrl);
	}
}
