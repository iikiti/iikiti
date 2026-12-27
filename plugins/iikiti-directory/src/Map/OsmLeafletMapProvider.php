<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Map;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Directory\Entity\DirectoryDefinition;

final readonly class OsmLeafletMapProvider implements DirectoryMapProviderInterface
{
	private const DEFAULT_TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
	private const DEFAULT_ATTRIBUTION = '© OpenStreetMap contributors';

	public function getKey(): string
	{
		return 'osm_leaflet';
	}

	public function getLabel(): string
	{
		return 'Leaflet + OpenStreetMap (Consent-Gated)';
	}

	public function getConsentServiceKey(): string
	{
		return 'osm_tiles';
	}

	public function getExternalOrigins(): array
	{
		return ['https://tile.openstreetmap.org'];
	}

	public function getClientConfig(DirectoryDefinition $directory): array
	{
		$cfg = $directory->getMapConfig();
		$rawTileUrl = is_string($cfg['tileUrl'] ?? null) ? trim($cfg['tileUrl']) : '';
		$tileUrl = self::DEFAULT_TILE_URL;
		if ('' !== $rawTileUrl && str_starts_with($rawTileUrl, 'https://')) {
			$probe = str_replace(['{z}', '{x}', '{y}', '{s}'], ['0', '0', '0', 'a'], $rawTileUrl);
			$parsed = UriHelper::parseAbsoluteAuthorityUrl($probe, ['https']);
			if (null !== $parsed && null === $parsed->getUsername() && null === $parsed->getPassword()) {
				$tileUrl = $rawTileUrl;
			}
		}

		$rawAttr = is_string($cfg['attribution'] ?? null) ? trim(strip_tags($cfg['attribution'])) : '';
		$attribution = '' !== $rawAttr ? mb_substr($rawAttr, 0, 200) : self::DEFAULT_ATTRIBUTION;
		$zoom = is_numeric($cfg['defaultZoom'] ?? null) ? max(1, min(19, (int) $cfg['defaultZoom'])) : 10;

		return [
			'providerKey' => $this->getKey(),
			'consentServiceKey' => $this->getConsentServiceKey(),
			'tileUrl' => $tileUrl,
			'attribution' => $attribution,
			'defaultZoom' => $zoom,
			'defaultCenter' => is_array($cfg['defaultCenter'] ?? null) ? $cfg['defaultCenter'] : [39.8283, -98.5795],
		];
	}
}
