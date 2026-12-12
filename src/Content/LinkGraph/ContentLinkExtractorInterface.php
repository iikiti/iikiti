<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\LinkGraph;

/**
 * Shared contract for extracting and classifying internal/external links (with
 * anchor text) from block trees and HTML content across plugins such as
 * `iikiti-content-health` and `iikiti-content-optimization`.
 */
interface ContentLinkExtractorInterface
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
	): array;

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
		string $anchorText = '',
	): ?ExtractedLink;

	/**
	 * @return list<array{href: string, text: string}>
	 */
	public function extractAnchorsFromHtml(string $html): array;
}
