<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service\Sitemap;

/**
 * Generates Google News Sitemap XML (`xmlns:news`) enforcing the 48-hour
 * publication window and 1,000-URL cap.
 */
final class NewsSitemapBuilder
{
	public const MAX_ITEMS = 1000;
	public const WINDOW_HOURS = 48;

	/**
	 * @param list<array{loc:string,title:string,publicationDate:\DateTimeInterface|string,keywords?:string}> $items
	 */
	public function build(
		array $items,
		string $publicationName,
		string $publicationLanguage = 'en',
		?\DateTimeImmutable $now = null,
	): string {
		$cutoff = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-'.self::WINDOW_HOURS.' hours');

		$writer = new \XMLWriter();
		$writer->openMemory();
		$writer->setIndent(true);
		$writer->setIndentString('  ');
		$writer->startDocument('1.0', 'UTF-8');
		$writer->startElement('urlset');
		$writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
		$writer->writeAttribute('xmlns:news', 'http://www.google.com/schemas/sitemap-news/0.9');

		$count = 0;
		foreach ($items as $item) {
			if ($count >= self::MAX_ITEMS) {
				break;
			}
			$pubDate = $item['publicationDate'] instanceof \DateTimeInterface
				? \DateTimeImmutable::createFromInterface($item['publicationDate'])
				: \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $item['publicationDate']);
			if (!$pubDate instanceof \DateTimeImmutable || $pubDate < $cutoff) {
				continue;
			}

			$writer->startElement('url');
			$writer->writeElement('loc', $item['loc']);
			$writer->startElement('news:news');
			$writer->startElement('news:publication');
			$writer->writeElement('news:name', $publicationName);
			$writer->writeElement('news:language', $publicationLanguage);
			$writer->endElement();
			$writer->writeElement('news:publication_date', $pubDate->format(\DateTimeInterface::ATOM));
			$writer->writeElement('news:title', $item['title']);
			if (isset($item['keywords']) && '' !== trim($item['keywords'])) {
				$writer->writeElement('news:keywords', trim($item['keywords']));
			}
			$writer->endElement();
			$writer->endElement();
			++$count;
		}

		$writer->endElement();
		$writer->endDocument();

		return $writer->outputMemory();
	}
}
