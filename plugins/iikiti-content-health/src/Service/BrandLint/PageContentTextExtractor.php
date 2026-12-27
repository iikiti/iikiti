<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\BrandLint;

use iikiti\CMS\Content\Compliance\ContentTextExtractorInterface;
use iikiti\CMS\Content\Compliance\ContentTextSegment;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;

/**
 * Extracts plain-text segments from Page objects and raw block trees while
 * stripping HTML safely via DOMDocument (LIBXML_NONET).
 */
final readonly class PageContentTextExtractor implements ContentTextExtractorInterface
{
	#[\Override]
	public function supports(DbObject $object): bool
	{
		return $object instanceof Page;
	}

	#[\Override]
	public function extract(DbObject $object, ?string $locale = null, bool $draft = true): array
	{
		if (!$object instanceof Page) {
			return [];
		}

		$normalizedLocale = null !== $locale && '' !== trim($locale) ? trim($locale) : null;
		$title = $object->getTitle($normalizedLocale);
		$tree = $object->getDynamicBlocksForLocale($normalizedLocale, draft: $draft) ??
			($draft ? $object->getDynamicBlocksForLocale($normalizedLocale, draft: false) : null) ??
			[];

		$segments = $this->extractFromTree($tree, $title);

		foreach ($object->getProperties() as $prop) {
			if ('meta_description' === $prop->getName()) {
				$metaDescription = $prop->getValue();
				if (is_string($metaDescription) && '' !== trim($metaDescription)) {
					array_unshift($segments, new ContentTextSegment(
						text: $this->normalizePlainText($metaDescription),
						blockId: null,
						field: 'metaDescription',
						regionId: 'meta',
					));
				}
				break;
			}
		}

		return $segments;
	}

	/**
	 * @param array<int|string, mixed> $tree
	 *
	 * @return list<ContentTextSegment>
	 */
	public function extractFromTree(array $tree, ?string $title = null): array
	{
		$segments = [];
		if (null !== $title && '' !== trim($title)) {
			$segments[] = new ContentTextSegment(
				text: $this->normalizePlainText($title),
				blockId: null,
				field: 'title',
				regionId: 'meta',
			);
		}

		$walk = function (array $nodes, string $regionId) use (&$walk, &$segments): void {
			foreach ($nodes as $node) {
				if (!is_array($node)) {
					continue;
				}
				$blockId = is_string($node['id'] ?? null) && '' !== $node['id'] ? $node['id'] : null;
				$content = is_array($node['content'] ?? null) ? $node['content'] : [];

				foreach (['text', 'title', 'heading', 'label', 'caption', 'alt', 'placeholder', 'ariaLabel', 'summary'] as $field) {
					$raw = $content[$field] ?? null;
					if (is_string($raw) && '' !== trim($raw)) {
						$plain = $this->normalizePlainText($raw);
						if ('' !== $plain) {
							$segments[] = new ContentTextSegment($plain, $blockId, $field, $regionId);
						}
					}
				}

				$html = $content['content'] ?? null;
				if (is_string($html) && '' !== trim($html)) {
					$plain = $this->stripHtml($html);
					if ('' !== $plain) {
						$segments[] = new ContentTextSegment($plain, $blockId, 'content', $regionId);
					}
				}

				if (is_array($node['children'] ?? null)) {
					$walk($node['children'], $regionId);
				}
			}
		};

		foreach ($tree as $regionId => $regionNodes) {
			if (is_array($regionNodes)) {
				$regionKey = (string) $regionId;
				$walk($regionNodes, '' !== $regionKey ? $regionKey : 'main');
			}
		}

		return $segments;
	}

	/**
	 * @param list<ContentTextSegment> $segments
	 */
	public function computeContentHash(array $segments): string
	{
		$parts = [];
		foreach ($segments as $segment) {
			$parts[] = $segment->regionId.'|'.($segment->blockId ?? '').'|'.$segment->field.'|'.$segment->text;
		}

		return hash('sha256', implode("\n", $parts));
	}

	private function stripHtml(string $html): string
	{
		if (!str_contains($html, '<') && !str_contains($html, '&')) {
			return $this->normalizePlainText($html);
		}

		$spacedHtml = (string) preg_replace('/(<\/?(?:p|div|li|h[1-6]|br|td|th|blockquote|tr|section|article|header|footer)(?:\s[^>]*)?>)/i', ' $1 ', $html);
		$dom = new \DOMDocument();
		$prev = libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="utf-8" ?><div>'.$spacedHtml.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);

		return $this->normalizePlainText($dom->textContent);
	}

	private function normalizePlainText(string $text): string
	{
		$decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$collapsed = preg_replace('/\s+/u', ' ', $decoded);

		return trim(is_string($collapsed) ? $collapsed : $decoded);
	}
}
