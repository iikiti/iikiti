<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidate;
use iikiti\Extension\RelatedContent\Contract\RelatedItemsProviderInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedQuery;
use iikiti\Extension\RelatedContent\Contract\RelationKind;

/**
 * Fallback `related` provider using shared `object_taxonomy_terms` overlap count
 * then recency. Enforces site scope and DAM grant/public/non-expired visibility in SQL.
 */
final readonly class SharedTermsFallbackProvider implements RelatedItemsProviderInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'fallback';
	}

	#[\Override]
	public function getRelationKinds(): array
	{
		return [RelationKind::Related];
	}

	#[\Override]
	public function getPriority(): int
	{
		return 10;
	}

	#[\Override]
	public function findCandidates(RelatedQuery $query): array
	{
		if ([] === $query->allowedTypes) {
			return [];
		}

		$termsTable = $this->tableNames->resolve('object_taxonomy_terms');
		$lookupTable = $this->tableNames->resolve('object_lookup');
		$grantsTable = $this->tableNames->resolve('digital_asset_site_grants');
		$nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT o.id, lower(o.type) AS type, COUNT(DISTINCT ot.term_id) AS overlap ".
				"FROM %s src ".
				"INNER JOIN %s ot ON ot.term_id = src.term_id ".
				"INNER JOIN %s o ON o.id = ot.object_id ".
				"WHERE src.object_id = :source_id ".
				"AND ot.object_id <> :source_id ".
				"AND lower(o.type) IN (:allowed_types) ".
				"AND (CASE WHEN lower(o.type) IN ('uploadeddigitalasset', 'externaldigitalasset') THEN ".
				"  EXISTS (SELECT 1 FROM %s g WHERE g.asset_id = o.id AND g.site_id = :site_id) ".
				"  AND o.asset_visibility = 'public' ".
				"  AND NOT (o.asset_expires_at IS NOT NULL AND o.asset_expires_at <= :asset_now AND o.asset_expiry_action = 'make_private') ".
				"ELSE o.site_id = :site_id END) ".
				"GROUP BY o.id, o.type, o.created_date ".
				"ORDER BY overlap DESC, o.created_date DESC, o.id DESC ".
				"LIMIT :limit",
				$termsTable,
				$termsTable,
				$lookupTable,
				$grantsTable,
			),
			[
				'source_id' => $query->sourceObjectId,
				'site_id' => $query->siteId,
				'asset_now' => $nowUtc,
				'allowed_types' => $query->allowedTypes,
				'limit' => max(1, $query->limit),
			],
			[
				'allowed_types' => ArrayParameterType::STRING,
			],
		);

		$candidates = [];
		foreach ($rows as $row) {
			$id = (int) ($row['id'] ?? 0);
			$type = (string) ($row['type'] ?? '');
			if ($id <= 0 || '' === $type) {
				continue;
			}
			$candidates[] = new RelatedCandidate($id, $type, 'fallback', (float) ($row['overlap'] ?? 0));
		}

		return $candidates;
	}
}
