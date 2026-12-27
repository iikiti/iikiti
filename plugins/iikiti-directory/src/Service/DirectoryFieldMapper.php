<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Service;

use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;

/**
 * Pure declarative mapper turning a validated form payload into CustomContentEntry
 * title, custom properties, normalized geo coordinates, and taxonomy term IDs.
 */
final readonly class DirectoryFieldMapper
{
	/**
	 * @param array<string,mixed>     $payload
	 * @param array<string,list<int>> $uploadedMediaIds fieldName => list of UploadedDigitalAsset IDs
	 *
	 * @return array{title:string,values:array<string,mixed>,termIds:list<int>,latitude:?float,longitude:?float,submitterEmail:?string}
	 */
	public function map(DirectorySubmissionProfile $profile, array $payload, array $uploadedMediaIds = []): array
	{
		$titleRaw = $this->extractDotValue($payload, $profile->getTitleFieldPath());
		$title = is_scalar($titleRaw) ? trim((string) $titleRaw) : '';

		$values = [];
		foreach ($profile->getFieldMap() as $sourcePath => $targetProp) {
			$targetProp = trim($targetProp);
			if ('' === $targetProp) {
				continue;
			}
			$val = $this->extractDotValue($payload, $sourcePath);
			if (null !== $val) {
				$values[$targetProp] = $val;
			}
		}

		foreach ($profile->getMediaMap() as $formField => $targetMediaField) {
			$targetMediaField = trim($targetMediaField);
			if ('' === $targetMediaField) {
				continue;
			}
			$ids = $uploadedMediaIds[$formField] ?? $uploadedMediaIds[$targetMediaField] ?? [];
			if ([] !== $ids) {
				$values[$targetMediaField] = 1 === count($ids) ? $ids[0] : array_values(array_unique($ids));
			}
		}

		$geoMap = $profile->getGeoMap();
		$latitude = null;
		$longitude = null;
		$latPath = is_string($geoMap['latPath'] ?? null) ? trim($geoMap['latPath']) : '';
		$lngPath = is_string($geoMap['lngPath'] ?? null) ? trim($geoMap['lngPath']) : '';
		if ('' !== $latPath && '' !== $lngPath) {
			$rawLat = $this->extractDotValue($payload, $latPath);
			$rawLng = $this->extractDotValue($payload, $lngPath);
			if (is_numeric($rawLat) && is_numeric($rawLng)) {
				$lat = (float) $rawLat;
				$lng = (float) $rawLng;
				if ($lat >= -90.0 && $lat <= 90.0 && $lng >= -180.0 && $lng <= 180.0) {
					$latitude = $lat;
					$longitude = $lng;
					$targetLat = is_string($geoMap['targetLatField'] ?? null) ? trim($geoMap['targetLatField']) : '';
					$targetLng = is_string($geoMap['targetLngField'] ?? null) ? trim($geoMap['targetLngField']) : '';
					if ('' !== $targetLat) {
						$values[$targetLat] = $latitude;
					}
					if ('' !== $targetLng) {
						$values[$targetLng] = $longitude;
					}
				}
			}
		}

		$termIds = $this->extractTermIds($profile->getTaxonomyMap(), $payload);

		$submitterEmail = null;
		$emailPath = $profile->getSubmitterEmailFieldPath();
		if (null !== $emailPath && '' !== $emailPath) {
			$rawEmail = $this->extractDotValue($payload, $emailPath);
			if (is_string($rawEmail)) {
				$candidate = strtolower(trim($rawEmail));
				if (false !== filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
					$submitterEmail = $candidate;
				}
			}
		}

		return [
			'title' => $title,
			'values' => $values,
			'termIds' => $termIds,
			'latitude' => $latitude,
			'longitude' => $longitude,
			'submitterEmail' => $submitterEmail,
		];
	}

	/**
	 * @param array<string,mixed> $taxonomyMap
	 * @param array<string,mixed> $payload
	 *
	 * @return list<int>
	 */
	private function extractTermIds(array $taxonomyMap, array $payload): array
	{
		$ids = [];

		$defaults = $taxonomyMap['defaultTermIds'] ?? null;
		if (is_array($defaults)) {
			foreach ($defaults as $tid) {
				if (is_numeric($tid) && (int) $tid > 0) {
					$ids[(int) $tid] = (int) $tid;
				}
			}
		}

		$fields = is_array($taxonomyMap['fields'] ?? null) ? $taxonomyMap['fields'] : $taxonomyMap;
		foreach ($fields as $sourcePath => $config) {
			if (!is_string($sourcePath) || 'defaultTermIds' === $sourcePath) {
				continue;
			}
			$raw = $this->extractDotValue($payload, $sourcePath);
			$candidates = is_array($raw) ? $raw : (null !== $raw ? [$raw] : []);
			foreach ($candidates as $item) {
				if (is_numeric($item) && (int) $item > 0) {
					$ids[(int) $item] = (int) $item;
				}
			}
		}

		return array_values($ids);
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public function extractDotValue(array $data, string $path): mixed
	{
		$current = $data;
		foreach (explode('.', trim($path)) as $segment) {
			if ('' === $segment || !is_array($current) || !array_key_exists($segment, $current)) {
				return null;
			}
			$current = $current[$segment];
		}

		return $current;
	}
}
