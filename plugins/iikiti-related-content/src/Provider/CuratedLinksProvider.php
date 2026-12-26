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
 * Returns editor-curated links first (highest priority) for both `related` and `goes_with`.
 */
final readonly class CuratedLinksProvider implements RelatedItemsProviderInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'curated';
	}

	#[\Override]
	public function getRelationKinds(): array
	{
		return [RelationKind::Related, RelationKind::GoesWith];
	}

	#[\Override]
	public function getPriority(): int
	{
		return 1000;
	}

	#[\Override]
	public function findCandidates(RelatedQuery $query): array
	{
		$linksTable = $this->tableNames->resolve('related_content_links');
		$lookupTable = $this->tableNames->resolve('object_lookup');

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT l.target_object_id AS id, lower(o.type) AS type '.
				'FROM %s l '.
				'INNER JOIN %s o ON o.id = l.target_object_id '.
				'WHERE l.site_id = :site_id AND l.source_object_id = :source_id AND l.relation_kind = :kind '.
				'ORDER BY l.position ASC, l.id ASC LIMIT :limit',
				$linksTable,
				$lookupTable,
			),
			[
				'site_id' => $query->siteId,
				'source_id' => $query->sourceObjectId,
				'kind' => $query->kind->value,
				'limit' => max(1, $query->limit),
			],
		);

		$candidates = [];
		foreach ($rows as $row) {
			$id = (int) ($row['id'] ?? 0);
			$type = (string) ($row['type'] ?? '');
			if ($id <= 0 || '' === $type) {
				continue;
			}
			$candidates[] = new RelatedCandidate($id, $type, 'curated', 1.0);
		}

		return $candidates;
	}

	/**
	 * @return list<int>
	 */
	public function findExcludedIds(int $siteId, int $sourceObjectId): array
	{
		$linksTable = $this->tableNames->resolve('related_content_links');
		$rows = $this->connection->fetchFirstColumn(
			sprintf(
				'SELECT target_object_id FROM %s WHERE site_id = :site_id AND source_object_id = :source_id AND relation_kind = :kind',
				$linksTable,
			),
			[
				'site_id' => $siteId,
				'source_id' => $sourceObjectId,
				'kind' => 'exclude',
			],
		);

		return array_map(static fn (int|string $id): int => (int) $id, $rows);
	}
}
