<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Service;

use iikiti\Extension\Feeds\Entity\PodcastShow;

/**
 * Generates Apple Podcasts (`itunes:*`) and Podcasting 2.0 (`podcast:*`)
 * compliant RSS 2.0 feeds plus a built-in Apple Podcasts validator.
 */
final class PodcastFeedGenerator
{
	/**
	 * @param list<array{
	 *     title: string,
	 *     link: string,
	 *     guid: string,
	 *     description: string,
	 *     audioUrl: string,
	 *     audioLength: int,
	 *     audioMimeType: string,
	 *     pubDate: \DateTimeInterface|string,
	 *     duration?: string,
	 *     season?: int,
	 *     episodeNumber?: int,
	 *     episodeType?: string,
	 *     explicit?: bool,
	 *     transcriptUrl?: string,
	 *     chaptersUrl?: string
	 * }> $episodes
	 */
	public function generate(PodcastShow $show, string $siteLink, string $selfUrl, array $episodes): string
	{
		$writer = new \XMLWriter();
		$writer->openMemory();
		$writer->setIndent(true);
		$writer->setIndentString('  ');
		$writer->startDocument('1.0', 'UTF-8');
		$writer->startElement('rss');
		$writer->writeAttribute('version', '2.0');
		$writer->writeAttribute('xmlns:itunes', 'http://www.itunes.com/dtds/podcast-1.0.dtd');
		$writer->writeAttribute('xmlns:podcast', 'https://podcastindex.org/namespace/1.0');
		$writer->writeAttribute('xmlns:atom', 'http://www.w3.org/2005/Atom');
		$writer->writeAttribute('xmlns:content', 'http://purl.org/rss/1.0/modules/content/');

		$writer->startElement('channel');
		$writer->writeElement('title', $show->getShowTitle());
		$writer->writeElement('link', $siteLink);
		$writer->writeElement('description', $show->getDescription());
		$writer->writeElement('language', $show->getLanguage());
		$writer->writeElement('itunes:author', $show->getAuthor());
		$writer->writeElement('itunes:explicit', $show->isExplicit() ? 'true' : 'false');
		$writer->writeElement('itunes:type', $show->getShowType());
		$writer->writeElement('podcast:locked', $show->isLocked() ? 'yes' : 'no');

		if ('' !== $show->getOwnerName() || '' !== $show->getOwnerEmail()) {
			$writer->startElement('itunes:owner');
			if ('' !== $show->getOwnerName()) {
				$writer->writeElement('itunes:name', $show->getOwnerName());
			}
			if ('' !== $show->getOwnerEmail()) {
				$writer->writeElement('itunes:email', $show->getOwnerEmail());
			}
			$writer->endElement();
		}

		if ('' !== $show->getArtworkUrl()) {
			$writer->startElement('itunes:image');
			$writer->writeAttribute('href', $show->getArtworkUrl());
			$writer->endElement();
		}

		foreach ($show->getCategories() as $category) {
			if ('' !== trim($category)) {
				$writer->startElement('itunes:category');
				$writer->writeAttribute('text', trim($category));
				$writer->endElement();
			}
		}

		$writer->startElement('atom:link');
		$writer->writeAttribute('href', $selfUrl);
		$writer->writeAttribute('rel', 'self');
		$writer->writeAttribute('type', 'application/rss+xml');
		$writer->endElement();

		foreach ($episodes as $ep) {
			$writer->startElement('item');
			$writer->writeElement('title', $ep['title']);
			$writer->writeElement('link', $ep['link']);
			$writer->startElement('guid');
			$writer->writeAttribute('isPermaLink', 'false');
			$writer->text($ep['guid']);
			$writer->endElement();
			$writer->writeElement('description', $ep['description']);
			$dt = $ep['pubDate'] instanceof \DateTimeInterface ? $ep['pubDate'] : new \DateTimeImmutable($ep['pubDate']);
			$writer->writeElement('pubDate', $dt->format(\DateTimeInterface::RSS));

			$writer->startElement('enclosure');
			$writer->writeAttribute('url', $ep['audioUrl']);
			$writer->writeAttribute('length', (string) max(0, $ep['audioLength']));
			$writer->writeAttribute('type', $ep['audioMimeType']);
			$writer->endElement();

			if (isset($ep['duration']) && '' !== $ep['duration']) {
				$writer->writeElement('itunes:duration', $ep['duration']);
			}
			if (isset($ep['season']) && $ep['season'] > 0) {
				$writer->writeElement('itunes:season', (string) $ep['season']);
			}
			if (isset($ep['episodeNumber']) && $ep['episodeNumber'] > 0) {
				$writer->writeElement('itunes:episode', (string) $ep['episodeNumber']);
			}
			if (isset($ep['episodeType']) && in_array($ep['episodeType'], ['full', 'trailer', 'bonus'], true)) {
				$writer->writeElement('itunes:episodeType', $ep['episodeType']);
			}
			if (isset($ep['explicit'])) {
				$writer->writeElement('itunes:explicit', $ep['explicit'] ? 'true' : 'false');
			}
			if (isset($ep['transcriptUrl']) && '' !== $ep['transcriptUrl']) {
				$writer->startElement('podcast:transcript');
				$writer->writeAttribute('url', $ep['transcriptUrl']);
				$writer->writeAttribute('type', 'text/vtt');
				$writer->endElement();
			}
			if (isset($ep['chaptersUrl']) && '' !== $ep['chaptersUrl']) {
				$writer->startElement('podcast:chapters');
				$writer->writeAttribute('url', $ep['chaptersUrl']);
				$writer->writeAttribute('type', 'application/json+chapters');
				$writer->endElement();
			}

			$writer->endElement();
		}

		$writer->endElement();
		$writer->endElement();
		$writer->endDocument();

		return $writer->outputMemory();
	}

	/**
	 * @param list<array<string, mixed>> $episodes
	 *
	 * @return list<string>
	 */
	public function validateShow(PodcastShow $show, array $episodes): array
	{
		$issues = [];
		if ('' === trim($show->getShowTitle())) {
			$issues[] = 'Show title is required.';
		}
		if ('' === trim($show->getDescription())) {
			$issues[] = 'Show description is required.';
		}
		if ('' === trim($show->getArtworkUrl())) {
			$issues[] = 'Show artwork URL (1400x1400–3000x3000 JPEG/PNG) is required for Apple Podcasts.';
		}
		if ([] === $show->getCategories()) {
			$issues[] = 'At least one Apple Podcasts category is required.';
		}
		foreach ($episodes as $idx => $ep) {
			if (!is_string($ep['audioUrl'] ?? null) || '' === trim($ep['audioUrl'])) {
				$issues[] = sprintf('Episode #%d is missing an audio enclosure URL.', $idx + 1);
			}
		}

		return $issues;
	}
}
