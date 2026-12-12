<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service;

use iikiti\CMS\Content\LinkGraph\CoreContentLinkExtractor;
use iikiti\CMS\Content\LinkGraph\ExtractedLink as CoreExtractedLink;
use iikiti\Extension\ContentHealth\Dto\ExtractedLink;
use iikiti\Extension\ContentHealth\Entity\ContentHealthBrokenLink;

/**
 * Extracts and classifies internal/external links from block trees, HTML rich
 * text, navigation menu items, and custom content entries by delegating to
 * core {@see CoreContentLinkExtractor}.
 */
final readonly class ContentLinkExtractor
{
	private CoreContentLinkExtractor $core;

	public function __construct(?CoreContentLinkExtractor $core = null)
	{
		$this->core = $core ?? new CoreContentLinkExtractor();
	}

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
		return array_map(
			static fn (CoreExtractedLink $link): ExtractedLink => new ExtractedLink(
				$link->sourceType,
				$link->sourceId,
				$link->sourceTitle,
				$link->sourcePath,
				$link->blockId,
				$link->url,
				CoreExtractedLink::SCOPE_EXTERNAL === $link->scope ? ContentHealthBrokenLink::SCOPE_EXTERNAL : ContentHealthBrokenLink::SCOPE_INTERNAL,
			),
			$this->core->extractFromBlockTree($sourceType, $sourceId, $sourceTitle, $sourcePath, $tree, $siteHosts),
		);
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
		$link = $this->core->classify($sourceType, $sourceId, $sourceTitle, $sourcePath, $blockId, $rawUrl, $siteHosts);
		if (null === $link) {
			return null;
		}

		return new ExtractedLink(
			$link->sourceType,
			$link->sourceId,
			$link->sourceTitle,
			$link->sourcePath,
			$link->blockId,
			$link->url,
			CoreExtractedLink::SCOPE_EXTERNAL === $link->scope ? ContentHealthBrokenLink::SCOPE_EXTERNAL : ContentHealthBrokenLink::SCOPE_INTERNAL,
		);
	}

	/**
	 * @return list<string>
	 */
	public function extractUrlsFromHtml(string $html): array
	{
		return array_map(
			static fn (array $anchor): string => $anchor['href'],
			$this->core->extractAnchorsFromHtml($html),
		);
	}
}
