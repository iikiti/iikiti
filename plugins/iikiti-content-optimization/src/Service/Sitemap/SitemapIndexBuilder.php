<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service\Sitemap;

/**
 * Builds `<sitemapindex>` and `<urlset>` XML documents with `<lastmod>` and
 * `<xhtml:link rel="alternate" hreflang="...">` support.
 */
final class SitemapIndexBuilder
{
	/**
	 * @param list<array{loc:string,lastmod?:string}> $sitemaps
	 */
	public function buildIndex(array $sitemaps): string
	{
		$writer = new \XMLWriter();
		$writer->openMemory();
		$writer->setIndent(true);
		$writer->setIndentString('  ');
		$writer->startDocument('1.0', 'UTF-8');
		$writer->startElement('sitemapindex');
		$writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

		foreach ($sitemaps as $sitemap) {
			$writer->startElement('sitemap');
			$writer->writeElement('loc', $sitemap['loc']);
			if (isset($sitemap['lastmod']) && '' !== trim($sitemap['lastmod'])) {
				$writer->writeElement('lastmod', trim($sitemap['lastmod']));
			}
			$writer->endElement();
		}

		$writer->endElement();
		$writer->endDocument();

		return $writer->outputMemory();
	}

	/**
	 * @param list<array{loc:string,lastmod?:string,alternates?:array<string,string>}> $urls
	 */
	public function buildUrlSet(array $urls): string
	{
		$hasAlternates = false;
		foreach ($urls as $u) {
			if (isset($u['alternates']) && [] !== $u['alternates']) {
				$hasAlternates = true;
				break;
			}
		}

		$writer = new \XMLWriter();
		$writer->openMemory();
		$writer->setIndent(true);
		$writer->setIndentString('  ');
		$writer->startDocument('1.0', 'UTF-8');
		$writer->startElement('urlset');
		$writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
		if ($hasAlternates) {
			$writer->writeAttribute('xmlns:xhtml', 'http://www.w3.org/1999/xhtml');
		}

		foreach ($urls as $url) {
			$writer->startElement('url');
			$writer->writeElement('loc', $url['loc']);
			if (isset($url['lastmod']) && '' !== trim($url['lastmod'])) {
				$writer->writeElement('lastmod', trim($url['lastmod']));
			}
			foreach ($url['alternates'] ?? [] as $hreflang => $href) {
				$writer->startElement('xhtml:link');
				$writer->writeAttribute('rel', 'alternate');
				$writer->writeAttribute('hreflang', $hreflang);
				$writer->writeAttribute('href', $href);
				$writer->endElement();
			}
			$writer->endElement();
		}

		$writer->endElement();
		$writer->endDocument();

		return $writer->outputMemory();
	}
}
