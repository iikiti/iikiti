<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service;

use iikiti\CMS\Content\LinkGraph\CoreContentLinkExtractor;
use iikiti\CMS\Content\LinkGraph\ExtractedLink;

/**
 * Detects orphan pages (published, indexable objects with 0 incoming internal
 * links) and computes inbound/outbound link counts using core link extraction.
 */
final readonly class OrphanPageDetector
{
	private CoreContentLinkExtractor $extractor;

	public function __construct(?CoreContentLinkExtractor $extractor = null)
	{
		$this->extractor = $extractor ?? new CoreContentLinkExtractor();
	}

	/**
	 * @param list<array{
	 *     objectType: string,
	 *     objectId: int,
	 *     title: string,
	 *     path: string,
	 *     indexable?: bool,
	 *     blockTree?: array<string, mixed>,
	 *     htmlContent?: string
	 * }> $objects
	 * @param list<string> $siteHosts
	 *
	 * @return array{
	 *     orphans: list<array{objectType:string,objectId:int,title:string,path:string,inboundCount:int,outboundCount:int}>,
	 *     counts: array<string, array{inbound:int,outbound:int}>
	 * }
	 */
	public function detect(array $objects, array $siteHosts = []): array
	{
		$pathToKey = [];
		/** @var array<string, int> $inbound */
		$inbound = [];
		/** @var array<string, int> $outbound */
		$outbound = [];
		foreach ($objects as $obj) {
			$normPath = $this->normalizePath($obj['path']);
			$key = $obj['objectType'].':'.$obj['objectId'];
			$pathToKey[$normPath] = $key;
			$inbound[$key] = 0;
			$outbound[$key] = 0;
		}

		foreach ($objects as $obj) {
			$sourceKey = $obj['objectType'].':'.$obj['objectId'];
			$links = [];
			if (isset($obj['blockTree']) && [] !== $obj['blockTree']) {
				$links = $this->extractor->extractFromBlockTree(
					$obj['objectType'],
					$obj['objectId'],
					$obj['title'],
					$obj['path'],
					$obj['blockTree'],
					$siteHosts,
				);
			}
			if (isset($obj['htmlContent']) && '' !== $obj['htmlContent']) {
				foreach ($this->extractor->extractAnchorsFromHtml($obj['htmlContent']) as $anchor) {
					$link = $this->extractor->classify($obj['objectType'], $obj['objectId'], $obj['title'], $obj['path'], null, $anchor['href'], $siteHosts, $anchor['text']);
					if (null !== $link) {
						$links[] = $link;
					}
				}
			}

			$seenTargets = [];
			foreach ($links as $link) {
				if (ExtractedLink::SCOPE_INTERNAL !== $link->scope) {
					continue;
				}
				$targetPath = $this->normalizePath($link->url);
				$targetKey = $pathToKey[$targetPath] ?? null;
				if (null === $targetKey || $targetKey === $sourceKey || isset($seenTargets[$targetKey])) {
					continue;
				}
				$seenTargets[$targetKey] = true;
				$outbound[$sourceKey] = ($outbound[$sourceKey] ?? 0) + 1;
				$inbound[$targetKey] = ($inbound[$targetKey] ?? 0) + 1;
			}
		}

		$counts = [];
		foreach ($inbound as $k => $inCount) {
			$counts[$k] = ['inbound' => $inCount, 'outbound' => $outbound[$k] ?? 0];
		}

		$orphans = [];
		foreach ($objects as $obj) {
			$normPath = $this->normalizePath($obj['path']);
			if ('/' === $normPath || false === ($obj['indexable'] ?? true)) {
				continue;
			}
			$key = $obj['objectType'].':'.$obj['objectId'];
			if (0 === ($inbound[$key] ?? 0)) {
				$orphans[] = [
					'objectType' => $obj['objectType'],
					'objectId' => $obj['objectId'],
					'title' => $obj['title'],
					'path' => $obj['path'],
					'inboundCount' => 0,
					'outboundCount' => $outbound[$key] ?? 0,
				];
			}
		}

		return ['orphans' => $orphans, 'counts' => $counts];
	}

	private function normalizePath(string $path): string
	{
		$qPos = strpos($path, '?');
		if (false !== $qPos) {
			$path = substr($path, 0, $qPos);
		}
		$hPos = strpos($path, '#');
		if (false !== $hPos) {
			$path = substr($path, 0, $hPos);
		}
		$trimmed = trim(strtolower($path), '/');

		return '' === $trimmed ? '/' : '/'.$trimmed;
	}
}
