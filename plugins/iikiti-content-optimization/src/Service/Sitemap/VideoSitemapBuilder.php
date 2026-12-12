<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service\Sitemap;

/**
 * Generates Google Video Sitemap XML (`xmlns:video`) validating required fields
 * (`thumbnail_loc`, `title`, `description`, and `content_loc` or `player_loc`).
 */
final class VideoSitemapBuilder
{
	/**
	 * @param list<array{
	 *     loc: string,
	 *     videos: list<array{
	 *         thumbnail_loc: string,
	 *         title: string,
	 *         description: string,
	 *         content_loc?: string,
	 *         player_loc?: string,
	 *         duration?: int,
	 *         publication_date?: string,
	 *         family_friendly?: bool,
	 *         live?: bool
	 *     }>
	 * }> $entries
	 */
	public function build(array $entries): string
	{
		$writer = new \XMLWriter();
		$writer->openMemory();
		$writer->setIndent(true);
		$writer->setIndentString('  ');
		$writer->startDocument('1.0', 'UTF-8');
		$writer->startElement('urlset');
		$writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
		$writer->writeAttribute('xmlns:video', 'http://www.google.com/schemas/sitemap-video/1.1');

		foreach ($entries as $entry) {
			$validVideos = [];
			foreach ($entry['videos'] as $video) {
				$hasSource = ('' !== trim($video['content_loc'] ?? '')) || ('' !== trim($video['player_loc'] ?? ''));
				if ('' === trim($video['thumbnail_loc']) || '' === trim($video['title']) || '' === trim($video['description']) || !$hasSource) {
					continue;
				}
				$validVideos[] = $video;
			}
			if ([] === $validVideos) {
				continue;
			}

			$writer->startElement('url');
			$writer->writeElement('loc', $entry['loc']);
			foreach ($validVideos as $video) {
				$writer->startElement('video:video');
				$writer->writeElement('video:thumbnail_loc', trim($video['thumbnail_loc']));
				$writer->writeElement('video:title', trim($video['title']));
				$writer->writeElement('video:description', trim($video['description']));
				if (isset($video['content_loc']) && '' !== trim($video['content_loc'])) {
					$writer->writeElement('video:content_loc', trim($video['content_loc']));
				}
				if (isset($video['player_loc']) && '' !== trim($video['player_loc'])) {
					$writer->writeElement('video:player_loc', trim($video['player_loc']));
				}
				if (isset($video['duration']) && $video['duration'] > 0) {
					$writer->writeElement('video:duration', (string) $video['duration']);
				}
				if (isset($video['publication_date']) && '' !== trim($video['publication_date'])) {
					$writer->writeElement('video:publication_date', trim($video['publication_date']));
				}
				if (isset($video['family_friendly'])) {
					$writer->writeElement('video:family_friendly', $video['family_friendly'] ? 'yes' : 'no');
				}
				if (isset($video['live'])) {
					$writer->writeElement('video:live', $video['live'] ? 'yes' : 'no');
				}
				$writer->endElement();
			}
			$writer->endElement();
		}

		$writer->endElement();
		$writer->endDocument();

		return $writer->outputMemory();
	}
}
