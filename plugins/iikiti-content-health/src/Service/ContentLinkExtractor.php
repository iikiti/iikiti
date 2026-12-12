<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentHealth\Dto\ExtractedLink;
use iikiti\Extension\ContentHealth\Entity\ContentHealthBrokenLink;

/**
 * Extracts and classifies internal/external links from block trees, HTML rich
 * text, navigation menu items, and custom content entries using {@see UriHelper}.
 */
final readonly class ContentLinkExtractor
{
	/**
	 * @param array<string, mixed> $tree
	 * @param list<string>         $siteHosts
	 *
	 * @return list<ExtractedLink>
	 */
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
					foreach ($this->extractUrlsFromHtml($content['content']) as $rawUrl) {
						$link = $this->classify($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $rawUrl, $siteHosts);
						if (null !== $link) {
							$results[] = $link;
						}
					}
				} elseif ('image' === $type && is_string($content['link'] ?? null) && '' !== trim($content['link'])) {
					$link = $this->classify($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $content['link'], $siteHosts);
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

	/**
	 * @param list<string> $siteHosts
	 */
	public function classify(
		string $sourceType,
		int $sourceId,
		string $sourceTitle,
		?string $sourcePath,
		?string $blockId,
		string $rawUrl,
		array $siteHosts = [],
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
			return new ExtractedLink($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $trimmed, ContentHealthBrokenLink::SCOPE_INTERNAL);
		}

		$parsed = UriHelper::parseAbsoluteAuthorityUrl($trimmed, ['http', 'https'], allowCredentials: false, maxLength: 2048);
		if (null !== $parsed) {
			$host = strtolower((string) $parsed->getAsciiHost());
			$normalizedSiteHosts = array_map(static fn (string $h): string => strtolower(trim($h)), $siteHosts);
			if ('' !== $host && in_array($host, $normalizedSiteHosts, true)) {
				$path = $parsed->getPath();
				$path = '' === $path ? '/' : $path;

				return new ExtractedLink($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $path, ContentHealthBrokenLink::SCOPE_INTERNAL);
			}

			return new ExtractedLink($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $trimmed, ContentHealthBrokenLink::SCOPE_EXTERNAL);
		}

		// Flag unsafe/malformed schemes like javascript: as internal invalid_url
		return new ExtractedLink($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $trimmed, ContentHealthBrokenLink::SCOPE_INTERNAL);
	}

	/**
	 * @return list<string>
	 */
	public function extractUrlsFromHtml(string $html): array
	{
		$dom = new \DOMDocument();
		$prev = libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="utf-8" ?><div>'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);

		$urls = [];
		$xpath = new \DOMXPath($dom);
		$anchors = $xpath->query('//a[@href]');
		if (false !== $anchors) {
			foreach ($anchors as $a) {
				if ($a instanceof \DOMElement) {
					$href = trim($a->getAttribute('href'));
					if ('' !== $href) {
						$urls[] = $href;
					}
				}
			}
		}

		return $urls;
	}
}
