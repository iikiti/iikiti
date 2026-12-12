<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\LinkGraph;

use iikiti\CMS\Url\UriHelper;

/**
 * Extracts and classifies internal/external links (including anchor text) from
 * block trees and HTML rich text using {@see UriHelper}.
 */
final readonly class CoreContentLinkExtractor implements ContentLinkExtractorInterface
{
	public function extractFromBlockTree(
		string $sourceType,
		int $sourceId,
		string $sourceTitle,
		?string $sourcePath,
		array $tree,
		array $siteHosts = [],
	): array {
		$results = [];
		$walk = function (array $nodes) use (&$walk, &$results, $sourceType, $sourceId, $sourceTitle, $sourcePath, $siteHosts): void {
			foreach ($nodes as $node) {
				if (!is_array($node)) {
					continue;
				}
				$blockId = is_string($node['id'] ?? null) ? $node['id'] : null;
				$type = is_string($node['type'] ?? null) ? strtolower($node['type']) : '';
				$content = is_array($node['content'] ?? null) ? $node['content'] : [];

				if ('text' === $type && is_string($content['content'] ?? null) && '' !== trim($content['content'])) {
					foreach ($this->extractAnchorsFromHtml($content['content']) as $anchor) {
						$link = $this->classify($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $anchor['href'], $siteHosts, $anchor['text']);
						if (null !== $link) {
							$results[] = $link;
						}
					}
				} elseif ('image' === $type && is_string($content['link'] ?? null) && '' !== trim($content['link'])) {
					$alt = is_string($content['alt'] ?? null) ? trim($content['alt']) : '';
					$link = $this->classify($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $content['link'], $siteHosts, $alt);
					if (null !== $link) {
						$results[] = $link;
					}
				} elseif (in_array($type, ['video_embed', 'social_embed'], true) && is_string($content['url'] ?? null) && '' !== trim($content['url'])) {
					$link = $this->classify($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $content['url'], $siteHosts);
					if (null !== $link) {
						$results[] = $link;
					}
				}

				if (is_array($node['children'] ?? null)) {
					$walk($node['children']);
				}
			}
		};

		foreach ($tree as $regionNodes) {
			if (is_array($regionNodes)) {
				$walk($regionNodes);
			}
		}

		return $results;
	}

	public function classify(
		string $sourceType,
		int $sourceId,
		string $sourceTitle,
		?string $sourcePath,
		?string $blockId,
		string $rawUrl,
		array $siteHosts = [],
		string $anchorText = '',
	): ?ExtractedLink {
		$trimmed = trim($rawUrl);
		if ('' === $trimmed || str_starts_with($trimmed, '#')) {
			return null;
		}
		$lower = strtolower($trimmed);
		if (str_starts_with($lower, 'mailto:') || str_starts_with($lower, 'tel:') || str_starts_with($lower, 'data:')) {
			return null;
		}

		if (UriHelper::isSafeInternalPath($trimmed)) {
			return new ExtractedLink($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $trimmed, ExtractedLink::SCOPE_INTERNAL, $anchorText);
		}

		$parsed = UriHelper::parseAbsoluteAuthorityUrl($trimmed, ['http', 'https'], allowCredentials: false, maxLength: 2048);
		if (null !== $parsed) {
			$host = strtolower((string) $parsed->getAsciiHost());
			$normalizedSiteHosts = array_map(static fn (string $h): string => strtolower(trim($h)), $siteHosts);
			if ('' !== $host && in_array($host, $normalizedSiteHosts, true)) {
				$path = $parsed->getPath();
				$path = '' === $path ? '/' : $path;

				return new ExtractedLink($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $path, ExtractedLink::SCOPE_INTERNAL, $anchorText);
			}

			return new ExtractedLink($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $trimmed, ExtractedLink::SCOPE_EXTERNAL, $anchorText);
		}

		// Flag unsafe/malformed schemes like javascript: as internal invalid_url
		return new ExtractedLink($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $trimmed, ExtractedLink::SCOPE_INTERNAL, $anchorText);
	}

	public function extractAnchorsFromHtml(string $html): array
	{
		$dom = new \DOMDocument();
		$prev = libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="utf-8" ?><div>'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);

		$anchors = [];
		$xpath = new \DOMXPath($dom);
		$nodes = $xpath->query('//a[@href]');
		if (false !== $nodes) {
			foreach ($nodes as $a) {
				if ($a instanceof \DOMElement) {
					$href = trim($a->getAttribute('href'));
					if ('' !== $href) {
						$text = trim(preg_replace('/\s+/', ' ', $a->textContent) ?? '');
						$anchors[] = ['href' => $href, 'text' => $text];
					}
				}
			}
		}

		return $anchors;
	}
}
