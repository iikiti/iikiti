<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Service;

/**
 * Generates standards-compliant RSS 2.0 XML (`application/rss+xml; charset=UTF-8`).
 */
final class RssFeedGenerator
{
	/**
	 * @param list<array{
	 *     title: string,
	 *     link: string,
	 *     guid?: string,
	 *     description?: string,
	 *     contentHtml?: string,
	 *     pubDate?: \DateTimeInterface|string,
	 *     author?: string,
	 *     categories?: list<string>
	 * }> $items
	 */
	public function generate(
		string $title,
		string $siteLink,
		string $selfUrl,
		string $description,
		string $language,
		array $items,
	): string {
		$writer = new \XMLWriter();
		$writer->openMemory();
		$writer->setIndent(true);
		$writer->setIndentString('  ');
		$writer->startDocument('1.0', 'UTF-8');
		$writer->startElement('rss');
		$writer->writeAttribute('version', '2.0');
		$writer->writeAttribute('xmlns:atom', 'http://www.w3.org/2005/Atom');
		$writer->writeAttribute('xmlns:content', 'http://purl.org/rss/1.0/modules/content/');

		$writer->startElement('channel');
		$writer->writeElement('title', $title);
		$writer->writeElement('link', $siteLink);
		$writer->writeElement('description', $description);
		$writer->writeElement('language', $language);
		$writer->startElement('atom:link');
		$writer->writeAttribute('href', $selfUrl);
		$writer->writeAttribute('rel', 'self');
		$writer->writeAttribute('type', 'application/rss+xml');
		$writer->endElement();

		foreach ($items as $item) {
			$writer->startElement('item');
			$writer->writeElement('title', $item['title']);
			$writer->writeElement('link', $item['link']);
			$writer->startElement('guid');
			$writer->writeAttribute('isPermaLink', isset($item['guid']) ? 'false' : 'true');
			$writer->text($item['guid'] ?? $item['link']);
			$writer->endElement();
			if (isset($item['description']) && '' !== $item['description']) {
				$writer->writeElement('description', self::cleanXmlText($item['description']));
			}
			if (isset($item['contentHtml']) && '' !== $item['contentHtml']) {
				$writer->startElement('content:encoded');
				$safeCdata = str_replace(']]>', ']]]]><![CDATA[>', self::cleanXmlText($item['contentHtml']));
				$writer->writeCdata($safeCdata);
				$writer->endElement();
			}
			if (isset($item['pubDate'])) {
				$dt = $item['pubDate'] instanceof \DateTimeInterface ?
					$item['pubDate'] :
					new \DateTimeImmutable($item['pubDate']);
				$writer->writeElement('pubDate', $dt->format(\DateTimeInterface::RSS));
			}
			if (isset($item['author']) && '' !== $item['author']) {
				$writer->writeElement('author', $item['author']);
			}
			foreach ($item['categories'] ?? [] as $cat) {
				if ('' !== trim($cat)) {
					$writer->writeElement('category', trim($cat));
				}
			}
			$writer->endElement();
		}

		$writer->endElement();
		$writer->endElement();
		$writer->endDocument();

		return $writer->outputMemory();
	}

	private static function cleanXmlText(string $text): string
	{
		return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? $text;
	}
}
