<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\EntityReference;

/**
 * DBAL-backed repository for the `entity_references` inverted dependency index.
 * Uses direct DBAL queries so updates inside Doctrine `postFlush()` never
 * trigger recursive ORM flushes.
 *
 * @extends ServiceEntityRepository<EntityReference>
 */
class EntityReferenceRepository extends ServiceEntityRepository
{
	public function __construct(
		ManagerRegistry $registry,
		private readonly DatabaseTableNameResolver $tableResolver,
	) {
		parent::__construct($registry, EntityReference::class);
	}

	/**
	 * Replaces all edges written by a specific contributor for a single source.
	 *
	 * @param list<array{
	 *   targetType: string,
	 *   targetId: string,
	 *   targetKey: ?string,
	 *   relationType: string,
	 *   fieldPath: string,
	 *   isDraft: bool,
	 *   isBroken: bool,
	 *   brokenReason: ?string,
	 * }> $edges
	 */
	public function replaceSourceReferences(
		string $sourceType,
		string $sourceId,
		string $contributorKey,
		int $siteId,
		array $edges,
	): void {
		$conn = $this->getConnection();
		$table = $this->table();
		$now = new \DateTimeImmutable()->format('Y-m-d H:i:s');

		$conn->transactional(static function (Connection $c) use ($table, $sourceType, $sourceId, $contributorKey, $siteId, $edges, $now): void {
			$c->executeStatement(
				"DELETE FROM {$table} WHERE site_id = :siteId AND source_type = :sourceType AND source_id = :sourceId AND contributor_key = :contributorKey",
				[
					'siteId' => $siteId,
					'sourceType' => $sourceType,
					'sourceId' => $sourceId,
					'contributorKey' => $contributorKey,
				],
				['siteId' => ParameterType::INTEGER],
			);

			if ([] === $edges) {
				return;
			}

			$deduped = [];
			foreach ($edges as $edge) {
				$fieldPath = mb_substr($edge['fieldPath'], 0, 255);
				$hash = EntityReference::computeEdgeHash(
					$siteId,
					$sourceType,
					$sourceId,
					$contributorKey,
					$edge['targetType'],
					$edge['targetId'],
					$edge['relationType'],
					$fieldPath,
					$edge['isDraft'],
				);
				$deduped[$hash] = [
					'site_id' => $siteId,
					'source_type' => $sourceType,
					'source_id' => $sourceId,
					'source_site_id' => $siteId,
					'target_type' => mb_substr($edge['targetType'], 0, 64),
					'target_id' => mb_substr($edge['targetId'], 0, 128),
					'target_key' => null !== $edge['targetKey'] ? mb_substr($edge['targetKey'], 0, 512) : null,
					'relation_type' => mb_substr($edge['relationType'], 0, 48),
					'field_path' => $fieldPath,
					'is_draft' => $edge['isDraft'],
					'is_broken' => $edge['isBroken'],
					'broken_reason' => null !== $edge['brokenReason'] ? mb_substr($edge['brokenReason'], 0, 64) : null,
					'contributor_key' => mb_substr($contributorKey, 0, 64),
					'edge_hash' => $hash,
					'updated_at' => $now,
				];
			}

			foreach (array_chunk(array_values($deduped), 100) as $chunk) {
				$placeholders = [];
				$params = [];
				$types = [];
				foreach ($chunk as $i => $row) {
					$placeholders[] = sprintf(
						'(:s%d, :st%d, :si%d, :ss%d, :tt%d, :ti%d, :tk%d, :rt%d, :fp%d, :id%d, :ib%d, :br%d, :ck%d, :eh%d, :ua%d)',
						$i,
						$i,
						$i,
						$i,
						$i,
						$i,
						$i,
						$i,
						$i,
						$i,
						$i,
						$i,
						$i,
						$i,
						$i,
					);
					$params["s{$i}"] = $row['site_id'];
					$params["st{$i}"] = $row['source_type'];
					$params["si{$i}"] = $row['source_id'];
					$params["ss{$i}"] = $row['source_site_id'];
					$params["tt{$i}"] = $row['target_type'];
					$params["ti{$i}"] = $row['target_id'];
					$params["tk{$i}"] = $row['target_key'];
					$params["rt{$i}"] = $row['relation_type'];
					$params["fp{$i}"] = $row['field_path'];
					$params["id{$i}"] = $row['is_draft'];
					$params["ib{$i}"] = $row['is_broken'];
					$params["br{$i}"] = $row['broken_reason'];
					$params["ck{$i}"] = $row['contributor_key'];
					$params["eh{$i}"] = $row['edge_hash'];
					$params["ua{$i}"] = $row['updated_at'];
					$types["id{$i}"] = ParameterType::BOOLEAN;
					$types["ib{$i}"] = ParameterType::BOOLEAN;
				}

				$sql = sprintf(
					'INSERT INTO %s (site_id, source_type, source_id, source_site_id, target_type, target_id, target_key, relation_type, field_path, is_draft, is_broken, broken_reason, contributor_key, edge_hash, updated_at) VALUES %s '.
					'ON CONFLICT (edge_hash) DO UPDATE SET '.
					'site_id = EXCLUDED.site_id, '.
					'source_site_id = EXCLUDED.source_site_id, '.
					'target_key = EXCLUDED.target_key, '.
					'is_broken = EXCLUDED.is_broken, '.
					'broken_reason = EXCLUDED.broken_reason, '.
					'updated_at = EXCLUDED.updated_at',
					$table,
					implode(', ', $placeholders),
				);

				$c->executeStatement($sql, $params, $types);
			}
		});
	}

	public function deleteForSource(string $sourceType, string $sourceId, ?int $siteId = null): void
	{
		$where = ['source_type = :sourceType', 'source_id = :sourceId'];
		$params = [
			'sourceType' => $sourceType,
			'sourceId' => $sourceId,
		];
		$types = [];
		if (null !== $siteId) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$types['siteId'] = ParameterType::INTEGER;
		}

		$this->getConnection()->executeStatement(
			"DELETE FROM {$this->table()} WHERE ".implode(' AND ', $where),
			$params,
			$types,
		);
	}

	public function deleteStaleForRebuild(\DateTimeImmutable $cutoff, ?int $siteId = null, ?string $sourceType = null): int
	{
		$clauses = ['updated_at < :cutoff'];
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:s')];
		$types = [];
		if (null !== $siteId) {
			$clauses[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$types['siteId'] = ParameterType::INTEGER;
		}
		if (null !== $sourceType) {
			$clauses[] = 'source_type = :sourceType';
			$params['sourceType'] = $sourceType;
		}

		return (int) $this->getConnection()->executeStatement(
			"DELETE FROM {$this->table()} WHERE ".implode(' AND ', $clauses),
			$params,
			$types,
		);
	}

	public function deleteForTargetRelation(string $targetType, string $targetId, string $relationType, ?int $siteId = null): int
	{
		$clauses = ['target_type = :targetType', 'target_id = :targetId', 'relation_type = :relationType'];
		$params = [
			'targetType' => $targetType,
			'targetId' => $targetId,
			'relationType' => $relationType,
		];
		$types = [];
		if (null !== $siteId && $siteId > 0) {
			$clauses[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$types['siteId'] = ParameterType::INTEGER;
		}

		return (int) $this->getConnection()->executeStatement(
			"DELETE FROM {$this->table()} WHERE ".implode(' AND ', $clauses),
			$params,
			$types,
		);
	}

	public function deleteAll(?int $siteId = null, ?string $sourceType = null): void
	{
		$clauses = [];
		$params = [];
		if (null !== $siteId) {
			$clauses[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
		}
		if (null !== $sourceType) {
			$clauses[] = 'source_type = :sourceType';
			$params['sourceType'] = $sourceType;
		}

		$sql = "DELETE FROM {$this->table()}";
		if ([] !== $clauses) {
			$sql .= ' WHERE '.implode(' AND ', $clauses);
		}

		$this->getConnection()->executeStatement($sql, $params);
	}

	/**
	 * Marks inbound edges targeting an entity (or secondary slug/path key) as broken.
	 * Returns the number of newly broken edges.
	 */
	public function markTargetBroken(
		string $targetType,
		string $targetId,
		int $siteId,
		string $reason,
		?string $targetKey = null,
		bool $allSites = false,
	): int {
		$now = new \DateTimeImmutable()->format('Y-m-d H:i:s');
		$where = ['target_type = :targetType', '(is_broken = FALSE OR broken_reason IS DISTINCT FROM :reason)'];
		$params = [
			'targetType' => $targetType,
			'reason' => mb_substr($reason, 0, 64),
			'now' => $now,
		];

		if (null !== $targetKey && '' !== $targetKey) {
			$where[] = '(target_id = :targetId OR target_key = :targetKey)';
			$params['targetId'] = $targetId;
			$params['targetKey'] = $targetKey;
		} else {
			$where[] = 'target_id = :targetId';
			$params['targetId'] = $targetId;
		}

		if (!$allSites) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		$sql = sprintf(
			'UPDATE %s SET is_broken = TRUE, broken_reason = :reason, updated_at = :now WHERE %s',
			$this->table(),
			implode(' AND ', $where),
		);

		return (int) $this->getConnection()->executeStatement($sql, $params);
	}

	/**
	 * Restores previously broken inbound edges when a target is republished or restored.
	 */
	public function markTargetRestored(
		string $targetType,
		string $targetId,
		int $siteId,
		?string $targetKey = null,
		bool $allSites = false,
	): int {
		$now = new \DateTimeImmutable()->format('Y-m-d H:i:s');
		$where = ['target_type = :targetType', 'is_broken = TRUE'];
		$params = [
			'targetType' => $targetType,
			'now' => $now,
		];

		if (null !== $targetKey && '' !== $targetKey) {
			$where[] = '(target_id = :targetId OR target_key = :targetKey)';
			$params['targetId'] = $targetId;
			$params['targetKey'] = $targetKey;
		} else {
			$where[] = 'target_id = :targetId';
			$params['targetId'] = $targetId;
		}

		if (!$allSites) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		$sql = sprintf(
			'UPDATE %s SET is_broken = FALSE, broken_reason = NULL, updated_at = :now WHERE %s',
			$this->table(),
			implode(' AND ', $where),
		);

		return (int) $this->getConnection()->executeStatement($sql, $params);
	}

	/**
	 * Marks ONLY path-keyed inbound edges matching `$targetKey` as broken
	 * (leaving ID-based edges such as `parent`, `menu_item`, `relation_field`,
	 * and `pipeline_context` untouched when a URL path changes).
	 *
	 * @param list<string> $relationTypes
	 */
	public function markTargetKeyBroken(
		string $targetType,
		string $targetKey,
		int $siteId,
		string $reason,
		array $relationTypes = ['link', 'form_redirect', 'redirect_target'],
	): int {
		$normalizedKey = ltrim(trim($targetKey), '/');
		if ('' === $normalizedKey || [] === $relationTypes) {
			return 0;
		}
		$now = new \DateTimeImmutable()->format('Y-m-d H:i:s');
		$sql = sprintf(
			'UPDATE %s SET is_broken = TRUE, broken_reason = :reason, updated_at = :now '.
			'WHERE target_type = :targetType AND target_key = :targetKey AND site_id = :siteId '.
			'AND relation_type IN (:relTypes) '.
			'AND (is_broken = FALSE OR broken_reason IS DISTINCT FROM :reason)',
			$this->table(),
		);

		return (int) $this->getConnection()->executeStatement(
			$sql,
			[
				'targetType' => $targetType,
				'targetKey' => $normalizedKey,
				'siteId' => $siteId,
				'reason' => mb_substr($reason, 0, 64),
				'now' => $now,
				'relTypes' => $relationTypes,
			],
			[
				'siteId' => ParameterType::INTEGER,
				'relTypes' => ArrayParameterType::STRING,
			],
		);
	}

	/**
	 * @param ?list<string> $allowedSourceTypes
	 *
	 * @return list<array<string, mixed>>
	 */
	public function findInbound(
		string $targetType,
		string $targetId,
		?int $siteId,
		int $limit = 50,
		int $offset = 0,
		?array $allowedSourceTypes = null,
	): array {
		$where = ['target_type = :targetType', 'target_id = :targetId'];
		$params = [
			'targetType' => $targetType,
			'targetId' => $targetId,
			'limit' => max(1, min(200, $limit)),
			'offset' => max(0, $offset),
		];
		$types = [
			'limit' => ParameterType::INTEGER,
			'offset' => ParameterType::INTEGER,
		];
		if (null !== $siteId) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$types['siteId'] = ParameterType::INTEGER;
		}
		if (null !== $allowedSourceTypes) {
			if ([] === $allowedSourceTypes) {
				return [];
			}
			$where[] = 'source_type IN (:allowedSourceTypes)';
			$params['allowedSourceTypes'] = $allowedSourceTypes;
			$types['allowedSourceTypes'] = ArrayParameterType::STRING;
		}

		$sql = sprintf(
			'SELECT id, site_id, source_type, source_id, source_site_id, target_type, target_id, target_key, relation_type, field_path, is_draft, is_broken, broken_reason, contributor_key, updated_at '.
			'FROM %s WHERE %s ORDER BY is_draft ASC, source_type ASC, source_id ASC, field_path ASC LIMIT :limit OFFSET :offset',
			$this->table(),
			implode(' AND ', $where),
		);

		return $this->getConnection()->fetchAllAssociative($sql, $params, $types);
	}

	/**
	 * @param ?list<string> $allowedSourceTypes
	 *
	 * @return array{total: int, live: int, draft: int}
	 */
	public function countInbound(string $targetType, string $targetId, ?int $siteId, ?array $allowedSourceTypes = null): array
	{
		$where = ['target_type = :targetType', 'target_id = :targetId'];
		$params = [
			'targetType' => $targetType,
			'targetId' => $targetId,
		];
		$types = [];
		if (null !== $siteId) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$types['siteId'] = ParameterType::INTEGER;
		}
		if (null !== $allowedSourceTypes) {
			if ([] === $allowedSourceTypes) {
				return ['total' => 0, 'live' => 0, 'draft' => 0];
			}
			$where[] = 'source_type IN (:allowedSourceTypes)';
			$params['allowedSourceTypes'] = $allowedSourceTypes;
			$types['allowedSourceTypes'] = ArrayParameterType::STRING;
		}

		$sql = sprintf(
			'SELECT COUNT(*) AS total, '.
			'COUNT(*) FILTER (WHERE is_draft = FALSE) AS live, '.
			'COUNT(*) FILTER (WHERE is_draft = TRUE) AS draft '.
			'FROM %s WHERE %s',
			$this->table(),
			implode(' AND ', $where),
		);

		$row = $this->getConnection()->fetchAssociative($sql, $params, $types);
		if (false === $row) {
			return ['total' => 0, 'live' => 0, 'draft' => 0];
		}

		return [
			'total' => (int) $row['total'],
			'live' => (int) $row['live'],
			'draft' => (int) $row['draft'],
		];
	}

	/**
	 * @param ?list<string> $allowedTargetTypes
	 *
	 * @return list<array<string, mixed>>
	 */
	public function findOutgoing(string $sourceType, string $sourceId, bool $brokenOnly = false, ?int $siteId = null, ?array $allowedTargetTypes = null): array
	{
		$where = ['source_type = :sourceType', 'source_id = :sourceId'];
		$params = [
			'sourceType' => $sourceType,
			'sourceId' => $sourceId,
		];
		$types = [];
		if ($brokenOnly) {
			$where[] = 'is_broken = TRUE';
		}
		if (null !== $siteId) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$types['siteId'] = ParameterType::INTEGER;
		}
		if (null !== $allowedTargetTypes) {
			if ([] === $allowedTargetTypes) {
				return [];
			}
			$where[] = 'target_type IN (:allowedTargetTypes)';
			$params['allowedTargetTypes'] = $allowedTargetTypes;
			$types['allowedTargetTypes'] = ArrayParameterType::STRING;
		}

		$sql = sprintf(
			'SELECT id, site_id, source_type, source_id, source_site_id, target_type, target_id, target_key, relation_type, field_path, is_draft, is_broken, broken_reason, contributor_key, updated_at '.
			'FROM %s WHERE %s ORDER BY is_broken DESC, is_draft ASC, field_path ASC, target_type ASC',
			$this->table(),
			implode(' AND ', $where),
		);

		return $this->getConnection()->fetchAllAssociative($sql, $params, $types);
	}

	/**
	 * @param ?list<string> $allowedTypes
	 *
	 * @return list<array<string, mixed>>
	 */
	public function findBroken(
		?int $siteId,
		?string $sourceType = null,
		?string $targetType = null,
		?string $reason = null,
		int $limit = 50,
		int $offset = 0,
		?array $allowedTypes = null,
	): array {
		if (null !== $allowedTypes && [] === $allowedTypes) {
			return [];
		}
		[$where, $params, $types] = $this->buildBrokenFilters($siteId, $sourceType, $targetType, $reason, $allowedTypes);
		$params['limit'] = max(1, min(200, $limit));
		$params['offset'] = max(0, $offset);
		$types['limit'] = ParameterType::INTEGER;
		$types['offset'] = ParameterType::INTEGER;

		$sql = sprintf(
			'SELECT id, site_id, source_type, source_id, source_site_id, target_type, target_id, target_key, relation_type, field_path, is_draft, is_broken, broken_reason, contributor_key, updated_at '.
			'FROM %s WHERE %s ORDER BY updated_at DESC, id DESC LIMIT :limit OFFSET :offset',
			$this->table(),
			implode(' AND ', $where),
		);

		return $this->getConnection()->fetchAllAssociative($sql, $params, $types);
	}

	/**
	 * @param ?list<string> $allowedTypes
	 */
	public function countBroken(
		?int $siteId,
		?string $sourceType = null,
		?string $targetType = null,
		?string $reason = null,
		?array $allowedTypes = null,
	): int {
		if (null !== $allowedTypes && [] === $allowedTypes) {
			return 0;
		}
		[$where, $params, $types] = $this->buildBrokenFilters($siteId, $sourceType, $targetType, $reason, $allowedTypes);
		$sql = sprintf('SELECT COUNT(*) FROM %s WHERE %s', $this->table(), implode(' AND ', $where));

		return (int) $this->getConnection()->fetchOne($sql, $params, $types);
	}

	/**
	 * Returns grouped inbound usage counts and broken outgoing counts for up to 200 items.
	 *
	 * @param list<array{type: string, id: string}> $items
	 *
	 * @return array<string, array{usedByCount: int, brokenOutgoingCount: int}>
	 */
	public function batchCounts(array $items, ?int $siteId): array
	{
		if ([] === $items) {
			return [];
		}

		$result = [];
		$typesSet = [];
		$idsSet = [];
		foreach ($items as $item) {
			$key = $item['type'].':'.$item['id'];
			$result[$key] = ['usedByCount' => 0, 'brokenOutgoingCount' => 0];
			$typesSet[$item['type']] = true;
			$idsSet[$item['id']] = true;
		}

		$typesList = array_keys($typesSet);
		$idsList = array_keys($idsSet);
		$table = $this->table();

		$siteClause = null !== $siteId ? ' AND site_id = :siteId' : '';
		$params = ['types' => $typesList, 'ids' => $idsList];
		$paramTypes = ['types' => ArrayParameterType::STRING, 'ids' => ArrayParameterType::STRING];
		if (null !== $siteId) {
			$params['siteId'] = $siteId;
		}

		$inboundRows = $this->getConnection()->fetchAllAssociative(
			"SELECT target_type, target_id, COUNT(DISTINCT source_type || ':' || source_id) AS cnt ".
			"FROM {$table} WHERE target_type IN (:types) AND target_id IN (:ids){$siteClause} ".
			'GROUP BY target_type, target_id',
			$params,
			$paramTypes,
		);
		foreach ($inboundRows as $row) {
			$key = ((string) $row['target_type']).':'.((string) $row['target_id']);
			if (isset($result[$key])) {
				$result[$key]['usedByCount'] = (int) $row['cnt'];
			}
		}

		$brokenRows = $this->getConnection()->fetchAllAssociative(
			'SELECT source_type, source_id, COUNT(*) AS cnt '.
			"FROM {$table} WHERE source_type IN (:types) AND source_id IN (:ids) AND is_broken = TRUE{$siteClause} ".
			'GROUP BY source_type, source_id',
			$params,
			$paramTypes,
		);
		foreach ($brokenRows as $row) {
			$key = ((string) $row['source_type']).':'.((string) $row['source_id']);
			if (isset($result[$key])) {
				$result[$key]['brokenOutgoingCount'] = (int) $row['cnt'];
			}
		}

		return $result;
	}

	/**
	 * Checks whether any inbound reference edge matching an internal path key exists.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function findByTargetKey(string $targetKey, int $siteId): array
	{
		$normalizedKey = ltrim(trim($targetKey), '/');
		if ('' === $normalizedKey) {
			return [];
		}

		return $this->getConnection()->fetchAllAssociative(
			'SELECT id, site_id, source_type, source_id, target_type, target_id, target_key, relation_type, field_path, is_draft, is_broken, broken_reason '.
			"FROM {$this->table()} WHERE target_key = :targetKey AND site_id = :siteId",
			[
				'targetKey' => $normalizedKey,
				'siteId' => $siteId,
			],
			['siteId' => ParameterType::INTEGER],
		);
	}

	/**
	 * @param ?list<string> $allowedTypes
	 *
	 * @return array{0: list<string>, 1: array<string, mixed>, 2: array<string, ParameterType|ArrayParameterType>}
	 */
	private function buildBrokenFilters(
		?int $siteId,
		?string $sourceType,
		?string $targetType,
		?string $reason,
		?array $allowedTypes = null,
	): array {
		$where = ['is_broken = TRUE'];
		$params = [];
		$types = [];
		if (null !== $siteId) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$types['siteId'] = ParameterType::INTEGER;
		}
		if (null !== $sourceType && '' !== $sourceType) {
			$where[] = 'source_type = :sourceType';
			$params['sourceType'] = $sourceType;
		}
		if (null !== $targetType && '' !== $targetType) {
			$where[] = 'target_type = :targetType';
			$params['targetType'] = $targetType;
		}
		if (null !== $reason && '' !== $reason) {
			$where[] = 'broken_reason = :reason';
			$params['reason'] = $reason;
		}
		if (null !== $allowedTypes) {
			$where[] = 'source_type IN (:allowedSourceTypes)';
			$where[] = 'target_type IN (:allowedTargetTypes)';
			$params['allowedSourceTypes'] = $allowedTypes;
			$params['allowedTargetTypes'] = $allowedTypes;
			$types['allowedSourceTypes'] = ArrayParameterType::STRING;
			$types['allowedTargetTypes'] = ArrayParameterType::STRING;
		}

		return [$where, $params, $types];
	}

	private function getConnection(): Connection
	{
		return $this->getEntityManager()->getConnection();
	}

	private function table(): string
	{
		return $this->tableResolver->resolve('entity_references');
	}
}
