<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\ReusableBlockUsage;

/** @extends ServiceEntityRepository<ReusableBlockUsage> */
class ReusableBlockUsageRepository extends ServiceEntityRepository
{
	public function __construct(
		ManagerRegistry $registry,
		private readonly ?DatabaseTableNameResolver $tableNames = null,
	) {
		parent::__construct($registry, ReusableBlockUsage::class);
	}

	/**
	 * @return list<ReusableBlockUsage>
	 */
	public function findByReusableBlockId(int|string $reusableBlockId, ?int $siteId = null): array
	{
		$qb = $this->createQueryBuilder('u')->
			andWhere('u.reusableBlockId = :id')->
			setParameter('id', $reusableBlockId);
		if (null !== $siteId) {
			$qb->andWhere('u.siteId = :siteId')->
				setParameter('siteId', $siteId);
		}

		/** @var list<ReusableBlockUsage> $results */
		$results = $qb->
			orderBy('u.contextType', \SortDirection::Ascending)->
			addOrderBy('u.contextId', \SortDirection::Ascending)->
			addOrderBy('u.isDraft', \SortDirection::Ascending)->
			addOrderBy('u.blockPath', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		return $results;
	}

	/**
	 * Counts distinct referencing contexts per reusable block ID.
	 *
	 * @param list<int|string> $reusableBlockIds
	 *
	 * @return array<int, int>
	 */
	public function countDistinctContextsByBlockIds(array $reusableBlockIds, ?int $siteId = null): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $reusableBlockIds), static fn (int $id): bool => $id > 0)));
		if ([] === $ids) {
			return [];
		}

		$connection = $this->getEntityManager()->getConnection();
		$table = $this->resolveTableName('reusable_block_usages');
		$placeholders = implode(', ', array_fill(0, count($ids), '?'));
		$params = $ids;
		$types = array_fill(0, count($ids), ParameterType::INTEGER);
		$siteWhere = '';
		if (null !== $siteId) {
			$siteWhere = ' AND site_id = ?';
			$params[] = $siteId;
			$types[] = ParameterType::INTEGER;
		}
		$rows = $connection->fetchAllAssociative(
			sprintf(
				'SELECT reusable_block_id, COUNT(DISTINCT (context_type || \':\' || context_id)) AS cnt FROM %s WHERE reusable_block_id IN (%s)%s GROUP BY reusable_block_id',
				$table,
				$placeholders,
				$siteWhere,
			),
			$params,
			$types,
		);

		$counts = [];
		foreach ($rows as $row) {
			$counts[(int) $row['reusable_block_id']] = (int) $row['cnt'];
		}

		return $counts;
	}

	public function deleteAll(): void
	{
		$connection = $this->getEntityManager()->getConnection();
		$connection->executeStatement(sprintf('DELETE FROM %s', $this->resolveTableName('reusable_block_usages')));
	}

	/**
	 * Returns distinct reusable block IDs referenced by a given source context.
	 *
	 * @return list<int>
	 */
	public function findReferencedBlockIdsForContext(string $contextType, int $contextId): array
	{
		$connection = $this->getEntityManager()->getConnection();
		$rows = $connection->fetchFirstColumn(
			sprintf(
				'SELECT DISTINCT reusable_block_id FROM %s WHERE context_type = :contextType AND context_id = :contextId',
				$this->resolveTableName('reusable_block_usages'),
			),
			[
				'contextType' => strtolower(trim($contextType)),
				'contextId' => $contextId,
			],
			['contextId' => ParameterType::INTEGER],
		);

		return array_map('intval', $rows);
	}

	/**
	 * Returns distinct context IDs of `reusable_block`s that reference `$targetBlockId`
	 * (used for transitive cycle detection).
	 *
	 * @return list<int>
	 */
	public function findParentReusableBlockIds(int $targetBlockId): array
	{
		$connection = $this->getEntityManager()->getConnection();
		$rows = $connection->fetchFirstColumn(
			sprintf(
				'SELECT DISTINCT context_id FROM %s WHERE reusable_block_id = :targetId AND context_type = \'reusable_block\'',
				$this->resolveTableName('reusable_block_usages'),
			),
			['targetId' => $targetBlockId],
			['targetId' => ParameterType::INTEGER],
		);

		return array_map('intval', $rows);
	}

	/**
	 * Atomically replaces all indexed usages for a single context using DBAL so
	 * it can run safely from Doctrine `postFlush` listeners without recursive ORM flushes.
	 *
	 * @param list<array{reusableBlockId: int, siteId: int, isDraft: bool, blockPath: string}> $usages
	 */
	public function replaceContextUsages(string $contextType, int|string $contextId, array $usages): void
	{
		$normalizedType = strtolower(trim($contextType));
		$connection = $this->getEntityManager()->getConnection();

		$connection->transactional(function () use ($connection, $normalizedType, $contextId, $usages): void {
			$this->deleteForContext($normalizedType, $contextId);
			if ([] === $usages) {
				return;
			}

			$usagesTable = $this->resolveTableName('reusable_block_usages');
			$objectLookup = $this->resolveTableName('object_lookup');
			$sql = sprintf(
				'INSERT INTO %s (reusable_block_id, context_type, context_id, site_id, is_draft, block_path) '.
				'SELECT ol.id, CAST(:contextType AS VARCHAR(32)), CAST(:contextId AS BIGINT), CAST(:siteId AS BIGINT), CAST(:isDraft AS BOOLEAN), CAST(:blockPath AS VARCHAR(255)) '.
				'FROM %s ol WHERE ol.id = :blockId AND LOWER(ol.type) = \'reusableblock\'',
				$usagesTable,
				$objectLookup,
			);

			$seen = [];
			foreach ($usages as $row) {
				$blockId = $row['reusableBlockId'];
				if ($blockId < 1) {
					continue;
				}
				$blockPath = mb_substr(trim($row['blockPath']), 0, 255);
				$isDraft = $row['isDraft'];
				$dedupeKey = $blockId.'|'.$blockPath.'|'.($isDraft ? '1' : '0');
				if (isset($seen[$dedupeKey])) {
					continue;
				}
				$seen[$dedupeKey] = true;

				$connection->executeStatement(
					$sql,
					[
						'blockId' => $blockId,
						'contextType' => $normalizedType,
						'contextId' => (int) $contextId,
						'siteId' => $row['siteId'],
						'isDraft' => $isDraft,
						'blockPath' => $blockPath,
					],
					[
						'blockId' => ParameterType::INTEGER,
						'contextId' => ParameterType::INTEGER,
						'siteId' => ParameterType::INTEGER,
						'isDraft' => ParameterType::BOOLEAN,
					],
				);
			}
		});
	}

	public function deleteForContext(string $contextType, int|string $contextId): void
	{
		$this->getEntityManager()->getConnection()->executeStatement(
			sprintf('DELETE FROM %s WHERE context_type = :contextType AND context_id = :contextId', $this->resolveTableName('reusable_block_usages')),
			[
				'contextType' => strtolower(trim($contextType)),
				'contextId' => (int) $contextId,
			],
			['contextId' => ParameterType::INTEGER],
		);
	}

	private function resolveTableName(string $table): string
	{
		if (null !== $this->tableNames) {
			return $this->tableNames->resolve($table);
		}

		return $this->getEntityManager()->getConnection()->quoteSingleIdentifier($table);
	}
}
