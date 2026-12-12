<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Service;

/**
 * Generates standards-compliant Atom 1.0 XML (`application/atom+xml; charset=UTF-8`).
 */
final class AtomFeedGenerator
{
	/**
	 * @param list<array{
	 *     title: string,
	 *     link: string,
	 *     id?: string,
	 *     summary?: string,
	 *     updated?: \DateTimeInterface|string,
	 *     author?: string
	 * }> $entries
	 */
	public function generate(
		string $title,
		string $siteLink,
		string $selfUrl,
		string $subtitle,
		array $entries,
		?\DateTimeInterface $updatedAt = null,
	): string {
		$writer = new \XMLWriter();
		$writer->openMemory();
		$writer->setIndent(true);
		$writer->setIndentString('  ');
		$writer->startDocument('1.0', 'UTF-8');
		$writer->startElement('feed');
		$writer->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');

		$writer->writeElement('id', $selfUrl);
		$writer->writeElement('title', $title);
		if ('' !== $subtitle) {
			$writer->writeElement('subtitle', $subtitle);
		}
		$writer->writeElement('updated', ($updatedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM));

		$writer->startElement('link');
		$writer->writeAttribute('href', $selfUrl);
		$writer->writeAttribute('rel', 'self');
		$writer->writeAttribute('type', 'application/atom+xml');
		$writer->endElement();

		$writer->startElement('link');
		$writer->writeAttribute('href', $siteLink);
		$writer->writeAttribute('rel', 'alternate');
		$writer->endElement();

		foreach ($entries as $entry) {
			$writer->startElement('entry');
			$writer->writeElement('id', $entry['id'] ?? $entry['link']);
			$writer->writeElement('title', $entry['title']);
			$writer->startElement('link');
			$writer->writeAttribute('href', $entry['link']);
			$writer->endElement();
			$dt = isset($entry['updated']) ?
				($entry['updated'] instanceof \DateTimeInterface ? $entry['updated'] : new \DateTimeImmutable($entry['updated'])) :
				new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$writer->writeElement('updated', $dt->format(\DateTimeInterface::ATOM));
			if (isset($entry['summary']) && '' !== $entry['summary']) {
				$writer->writeElement('summary', $entry['summary']);
			}
			if (isset($entry['author']) && '' !== $entry['author']) {
				$writer->startElement('author');
				$writer->writeElement('name', $entry['author']);
				$writer->endElement();
			}
			$writer->endElement();
		}

		$writer->endElement();
		$writer->endDocument();

		return $writer->outputMemory();
	}
}
