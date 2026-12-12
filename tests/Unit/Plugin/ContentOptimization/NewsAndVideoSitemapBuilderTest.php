<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\ContentOptimization;

use iikiti\Extension\ContentOptimization\Service\Sitemap\NewsSitemapBuilder;
use iikiti\Extension\ContentOptimization\Service\Sitemap\SitemapIndexBuilder;
use iikiti\Extension\ContentOptimization\Service\Sitemap\VideoSitemapBuilder;
use PHPUnit\Framework\TestCase;

final class NewsAndVideoSitemapBuilderTest extends TestCase
{
	public function testBuildsNewsVideoAndIndexSitemaps(): void
	{
		$now = new \DateTimeImmutable('2026-12-12T18:00:00Z');
		$news = (new NewsSitemapBuilder())->build([
			['loc' => 'https://acme.example/news/recent', 'title' => 'Breaking Update', 'publicationDate' => '2026-12-12T12:00:00Z'],
			['loc' => 'https://acme.example/news/old', 'title' => 'Old Article', 'publicationDate' => '2026-12-01T12:00:00Z'],
		], 'Acme News', 'en', $now);

		self::assertStringContainsString('xmlns:news="http://www.google.com/schemas/sitemap-news/0.9"', $news);
		self::assertStringContainsString('Breaking Update', $news);
		self::assertStringNotContainsString('Old Article', $news);

		$video = (new VideoSitemapBuilder())->build([
			[
				'loc' => 'https://acme.example/watch',
				'videos' => [
					[
						'thumbnail_loc' => 'https://acme.example/thumb.jpg',
						'title' => 'Product Demo',
						'description' => 'Full walkthrough',
						'content_loc' => 'https://acme.example/demo.mp4',
						'duration' => 120,
					],
					[
						'thumbnail_loc' => '',
						'title' => 'Invalid Missing Thumb',
						'description' => 'Ignored',
						'content_loc' => 'https://acme.example/bad.mp4',
					],
				],
			],
		]);
		self::assertStringContainsString('xmlns:video="http://www.google.com/schemas/sitemap-video/1.1"', $video);
		self::assertStringContainsString('Product Demo', $video);
		self::assertStringNotContainsString('Invalid Missing Thumb', $video);

		$index = (new SitemapIndexBuilder())->buildIndex([
			['loc' => 'https://acme.example/sitemap-pages-1.xml', 'lastmod' => '2026-12-12'],
			['loc' => 'https://acme.example/news-sitemap.xml'],
		]);
		self::assertStringContainsString('<sitemapindex', $index);
		self::assertStringContainsString('news-sitemap.xml', $index);

		$urlset = (new SitemapIndexBuilder())->buildUrlSet([
			[
				'loc' => 'https://acme.example/en/about',
				'lastmod' => '2026-12-12',
				'alternates' => ['en' => 'https://acme.example/en/about', 'es' => 'https://acme.example/es/acerca'],
			],
		]);
		self::assertStringContainsString('xmlns:xhtml="http://www.w3.org/1999/xhtml"', $urlset);
		self::assertStringContainsString('hreflang="es"', $urlset);
	}
}
