<?php

declare(strict_types=1);

namespace iikiti\CMS\DigitalAsset\PerceptualHash;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Service\DigitalAssetSerializer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Coordinates threshold clamping, site-scoped near-duplicate lookup, and
 * consistent match serialization for admin and editor endpoints.
 */
final class PerceptualDuplicateFinder
{
	public function __construct(
		private readonly DigitalAssetRepository $assets,
		private readonly DigitalAssetSerializer $serializer,
		#[Autowire('%asset_perceptual_max_distance%')]
		private readonly int $defaultMaxDistance = 10,
	) {
	}

	/**
	 * @param list<int|string> $siteIds
	 *
	 * @return list<array<string,mixed>>
	 */
	public function findMatches(
		?string $dhash,
		?string $phash,
		array $siteIds,
		bool $isGlobalAdmin,
		?int $maxDistance = null,
		int|string|null $excludeAssetId = null,
		int $limit = 10,
		bool $requireAllSitesManageable = false,
	): array {
		$normalizedDhash = null !== $dhash && PerceptualHashEncoder::isValidHexHash($dhash) ? strtolower(trim($dhash)) : null;
		$normalizedPhash = null !== $phash && PerceptualHashEncoder::isValidHexHash($phash) ? strtolower(trim($phash)) : null;
		if (null === $normalizedDhash && null === $normalizedPhash) {
			return [];
		}

		$clampedDistance = max(0, min(32, $maxDistance ?? $this->defaultMaxDistance));
		$clampedLimit = max(1, min(25, $limit));

		$rows = $this->assets->findNearDuplicatesForSites(
			$normalizedDhash,
			$normalizedPhash,
			$siteIds,
			$isGlobalAdmin,
			$clampedDistance,
			$excludeAssetId,
			$clampedLimit,
			$requireAllSitesManageable,
		);
		if ([] === $rows) {
			return [];
		}

		$matchedAssets = array_map(static fn (array $row): AbstractDigitalAsset => $row['asset'], $rows);
		$serialized = $this->serializer->serializeMany($matchedAssets, null, false);

		$out = [];
		foreach ($rows as $index => $row) {
			$out[] = [
				'asset' => $serialized[$index],
				'dhashDistance' => $row['dhashDistance'],
				'phashDistance' => $row['phashDistance'],
				'minDistance' => $row['minDistance'],
				'similarity' => $row['similarity'],
			];
		}

		return $out;
	}

	/**
	 * @param list<int|string> $siteIds
	 *
	 * @return list<array<string,mixed>>
	 */
	public function findSimilarToAsset(
		AbstractDigitalAsset $asset,
		array $siteIds,
		bool $isGlobalAdmin,
		?int $maxDistance = null,
		int $limit = 10,
		bool $requireAllSitesManageable = false,
	): array {
		return $this->findMatches(
			$asset->getDhash(),
			$asset->getPhash(),
			$siteIds,
			$isGlobalAdmin,
			$maxDistance,
			$asset->getId(),
			$limit,
			$requireAllSitesManageable,
		);
	}
}
