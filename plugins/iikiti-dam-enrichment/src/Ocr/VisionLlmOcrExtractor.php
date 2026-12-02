<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Ocr;

use iikiti\Extension\DamEnrichment\Provider\AiEnrichmentProviderInterface;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;

/**
 * Performs OCR over rendered PDF page images via the configured Vision LLM,
 * bounded to `min($config->ocrMaxPages, 5)` pages and 2 MB per page.
 */
final class VisionLlmOcrExtractor
{
	private const MAX_VISION_PAGES = 5;
	private const MAX_PAGE_BYTES = 2_097_152; // 2 MB

	/**
	 * @param list<string> $pagePaths
	 */
	public function ocrPages(array $pagePaths, AiEnrichmentProviderInterface $provider, DamEnrichmentConfig $config): string
	{
		$limit = min(self::MAX_VISION_PAGES, max(1, $config->ocrMaxPages));
		$chunks = [];
		$totalBytes = 0;

		foreach (array_slice($pagePaths, 0, $limit) as $index => $pagePath) {
			$size = is_file($pagePath) ? filesize($pagePath) : false;
			if (false === $size || $size <= 0 || $size > self::MAX_PAGE_BYTES) {
				continue;
			}
			$bytes = file_get_contents($pagePath);
			if (!is_string($bytes) || '' === $bytes) {
				continue;
			}

			$pageText = $provider->extractOcrText($bytes, 'image/png', $config);
			if (null === $pageText || '' === trim($pageText)) {
				continue;
			}

			$cleaned = mb_scrub(str_replace("\0", '', trim($pageText)), 'UTF-8');
			$entry = sprintf("--- Page %d ---\n%s", $index + 1, $cleaned);
			$entryBytes = strlen($entry);
			if ($totalBytes + $entryBytes > $config->maxOcrBytes) {
				$remaining = max(0, $config->maxOcrBytes - $totalBytes);
				if ($remaining > 0) {
					$chunks[] = mb_strcut($entry, 0, $remaining, 'UTF-8');
				}
				break;
			}
			$chunks[] = $entry;
			$totalBytes += $entryBytes + 2;
		}

		return trim(implode("\n\n", $chunks));
	}
}
