<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Search\Service\SearchService;

/**
 * Shared site-scope and type-safety guard used on both read and write paths.
 *
 * - DAM assets (`uploadeddigitalasset`, `externaldigitalasset`) require a
 *   `digital_asset_site_grants` row for the current site AND public non-expired
 *   visibility (`make_private` expiry in UTC).
 * - All other types require strict `objects.site_id === $siteId` (no `site_id = 0` fallback).
 * - Sensitive denied types and types without a registered presenter are always rejected.
 */
final readonly class RelatedSiteScope
{
	/** @var list<string> */
	public const ASSET_TYPES = ['uploadeddigitalasset', 'externaldigitalasset'];

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private RelatedPresenterRegistry $presenterRegistry,
		private ?EntityManagerInterface $entityManager = null,
	) {
	}

	/**
	 * @param list<DbObject> $objects
	 *
	 * @return list<DbObject>
	 */
	public function filterAllowed(array $objects, int $siteId): array
	{
		if ($siteId <= 0 || [] === $objects) {
			return [];
		}

		$assetIds = [];
		$candidates = [];
		foreach ($objects as $object) {
			$id = (int) ($object->getId() ?? 0);
			if ($id <= 0) {
				continue;
			}
			$type = DbObjectTypeResolver::resolve($object, $this->entityManager);
			if (!$this->isTypeAllowed($type)) {
				continue;
			}
			if (in_array($type, self::ASSET_TYPES, true)) {
				$assetIds[] = $id;
			} elseif ((int) $object->getSiteId() !== $siteId) {
				continue;
			}
			$candidates[] = $object;
		}

		$allowedAssetIds = [] !== $assetIds ? $this->fetchGrantedPublicAssetIds($assetIds, $siteId) : [];

		$allowed = [];
		foreach ($candidates as $object) {
			$type = DbObjectTypeResolver::resolve($object, $this->entityManager);
			if (in_array($type, self::ASSET_TYPES, true)) {
				$id = (int) ($object->getId() ?? 0);
				if (!isset($allowedAssetIds[$id])) {
					continue;
				}
			}
			$allowed[] = $object;
		}

		return $allowed;
	}

	public function isAllowed(DbObject $object, int $siteId): bool
	{
		return [] !== $this->filterAllowed([$object], $siteId);
	}

	public function isTypeAllowed(string $objectType): bool
	{
		$normalized = strtolower(trim($objectType));
		if ('' === $normalized || in_array($normalized, SearchService::SENSITIVE_DENIED_TYPES, true)) {
			return false;
		}

		return $this->presenterRegistry->hasPresenterFor($normalized);
	}

	/**
	 * @param list<int> $assetIds
	 *
	 * @return array<int, true>
	 */
	private function fetchGrantedPublicAssetIds(array $assetIds, int $siteId): array
	{
		$uniqueIds = array_values(array_unique(array_filter($assetIds, static fn (int $id): bool => $id > 0)));
		if ([] === $uniqueIds) {
			return [];
		}

		$lookupTable = $this->tableNames->resolve('object_lookup');
		$grantsTable = $this->tableNames->resolve('digital_asset_site_grants');
		$nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

		$rows = $this->connection->fetchFirstColumn(
			sprintf(
				"SELECT asset_object.id FROM %s asset_object ".
				"INNER JOIN %s site_grant ON site_grant.asset_id = asset_object.id ".
				"WHERE asset_object.id IN (:ids) ".
				"AND site_grant.site_id = :site_id ".
				"AND asset_object.asset_visibility = 'public' ".
				"AND NOT (asset_object.asset_expires_at IS NOT NULL AND asset_object.asset_expires_at <= :asset_now AND asset_object.asset_expiry_action = 'make_private')",
				$lookupTable,
				$grantsTable,
			),
			[
				'ids' => $uniqueIds,
				'site_id' => $siteId,
				'asset_now' => $nowUtc,
			],
			[
				'ids' => ArrayParameterType::INTEGER,
			],
		);

		$allowed = [];
		foreach ($rows as $id) {
			$allowed[(int) $id] = true;
		}

		return $allowed;
	}
}
