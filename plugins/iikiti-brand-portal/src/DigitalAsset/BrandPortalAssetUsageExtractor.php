<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\DigitalAsset;

use iikiti\CMS\DigitalAsset\Usage\AssetUsageExtractorInterface;

/**
 * Reports DAM asset references stored in Brand Portal JSON payloads
 * (`logoAssets`, `watermarkConfig.assetId`).
 */
final class BrandPortalAssetUsageExtractor implements AssetUsageExtractorInterface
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

		$refs = [];
		if (isset($value['logoAssets']) && is_array($value['logoAssets'])) {
			foreach ($value['logoAssets'] as $index => $logo) {
				if (is_array($logo) && isset($logo['assetId']) && is_numeric($logo['assetId']) && (int) $logo['assetId'] > 0) {
					$refs[] = [
						'assetId' => (int) $logo['assetId'],
						'fieldPath' => sprintf('%s.logoAssets[%d].assetId', $basePath, (int) $index),
					];
				}
			}
		}

		if (isset($value['watermarkConfig']) && is_array($value['watermarkConfig'])) {
			$wmAssetId = $value['watermarkConfig']['assetId'] ?? null;
			if (is_numeric($wmAssetId) && (int) $wmAssetId > 0) {
				$refs[] = [
					'assetId' => (int) $wmAssetId,
					'fieldPath' => $basePath.'.watermarkConfig.assetId',
				];
			}
		}

		return $refs;
	}
}
