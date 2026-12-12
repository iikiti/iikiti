<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Storage;

use iikiti\CMS\DigitalAsset\Usage\AssetUsageExtractorInterface;

/**
 * Extracts DAM WOFF2 font asset references from DesignTokenSet `settings`
 * payloads so DAM "Where Used" protects active webfonts from deletion.
 */
final readonly class DesignTokenFontUsageExtractor implements AssetUsageExtractorInterface
{
	/**
	 * @return list<array{assetId?: int, publicToken?: string, fieldPath: string}>
	 */
	#[\Override]
	public function extractFromValue(mixed $value, string $basePath): array
	{
		if (!is_array($value)) {
			return [];
		}

		$fontFaces = $value['font_faces'] ?? null;
		if (!is_array($fontFaces)) {
			return [];
		}

		$refs = [];
		foreach ($fontFaces as $index => $face) {
			if (!is_array($face)) {
				continue;
			}
			$assetId = $face['assetId'] ?? null;
			$publicToken = $face['publicToken'] ?? null;
			$fieldPath = sprintf('%s.font_faces[%d]', $basePath, (int) $index);

			if (is_int($assetId) && $assetId > 0) {
				$refs[] = ['assetId' => $assetId, 'fieldPath' => $fieldPath];
			} elseif (is_string($publicToken) && 1 === preg_match('/^[a-f0-9]{64}$/', $publicToken)) {
				$refs[] = ['publicToken' => $publicToken, 'fieldPath' => $fieldPath];
			}
		}

		return $refs;
	}
}
