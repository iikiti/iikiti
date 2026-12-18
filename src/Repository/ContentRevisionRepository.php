<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\ContentRevision;

/**
 * Read-only access to content revisions (a documented standalone repository:
 * revisions are append-only history rows, not DbObjects). Every lookup is scoped
 * by the target's site so queries prune to one site partition.
 *
 * @extends ServiceEntityRepository<ContentRevision>
 */
class ContentRevisionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ContentRevision::class);
	}

	public function findOneByNumber(int|string $siteId, string $targetType, int|string $targetId, int $revisionNumber): ?ContentRevision
	{
		return $this->findOneBy([
			'siteId' => $siteId,
			'targetType' => $targetType,
			'targetId' => $targetId,
			'revisionNumber' => $revisionNumber,
		]);
	}

	public function findLatest(int|string $siteId, string $targetType, int|string $targetId): ?ContentRevision
	{
		return $this->findOneBy(
			['siteId' => $siteId, 'targetType' => $targetType, 'targetId' => $targetId],
			['revisionNumber' => 'DESC'],
		);
	}

	public function findLatestByState(int|string $siteId, string $targetType, int|string $targetId, RevisionState $state): ?ContentRevision
	{
		return $this->findOneBy(
			['siteId' => $siteId, 'targetType' => $targetType, 'targetId' => $targetId, 'state' => $state->value],
			['revisionNumber' => 'DESC'],
		);
	}

	/**
	 * Cursor-paginated metadata list. Explicitly projects only metadata columns
	 * so large blocks/settings JSONB blobs are never fetched for timeline views.
	 *
	 * @return array{items:list<array<string,mixed>>, nextCursor:?int}
	 */
	public function listMetadata(
		int|string $siteId,
		string $targetType,
		int|string $targetId,
		?RevisionKind $kind = null,
		?RevisionState $state = null,
		?int $beforeRevisionNumber = null,
		int $limit = 50,
	): array {
		$limit = max(1, min(100, $limit));
		$qb = $this->createQueryBuilder('r')->
			select(
				'r.id',
				'r.siteId',
				'r.targetType',
				'r.targetId',
				'r.revisionNumber',
				'r.kind',
				'r.state',
				'r.contentHash',
				'r.schemaVersion',
				'r.authorId',
				'r.authorLabel',
				'r.changeNote',
				'r.metadata',
				'r.createdDate',
			)->
			where('r.siteId = :siteId')->
			andWhere('r.targetType = :targetType')->
			andWhere('r.targetId = :targetId')->
			setParameter('siteId', $siteId)->
			setParameter('targetType', $targetType)->
			setParameter('targetId', $targetId)->
			orderBy('r.revisionNumber', \SortDirection::Descending)->
			setMaxResults($limit + 1);

		if (null !== $kind) {
			$qb->andWhere('r.kind = :kind')->setParameter('kind', $kind->value);
		}
		if (null !== $state) {
			$qb->andWhere('r.state = :state')->setParameter('state', $state->value);
		}
		if (null !== $beforeRevisionNumber) {
			$qb->andWhere('r.revisionNumber < :before')->setParameter('before', $beforeRevisionNumber);
		}

		/** @var list<array<string,mixed>> $rows */
		$rows = $qb->getQuery()->getArrayResult();
		$hasMore = count($rows) > $limit;
		if ($hasMore) {
			array_pop($rows);
		}

		$items = array_map(static function (array $row): array {
			$created = $row['createdDate'] ?? null;

			return [
				'id' => (string) $row['id'],
				'siteId' => (int) $row['siteId'],
				'targetType' => (string) $row['targetType'],
				'targetId' => (int) $row['targetId'],
				'revisionNumber' => (int) $row['revisionNumber'],
				'kind' => (string) $row['kind'],
				'state' => (string) $row['state'],
				'contentHash' => (string) $row['contentHash'],
				'schemaVersion' => (int) $row['schemaVersion'],
				'authorId' => null === $row['authorId'] ? null : (string) $row['authorId'],
				'authorLabel' => null === $row['authorLabel'] ? null : (string) $row['authorLabel'],
				'changeNote' => null === $row['changeNote'] ? null : (string) $row['changeNote'],
				'metadata' => is_array($row['metadata'] ?? null) ? $row['metadata'] : null,
				'createdDate' => $created instanceof \DateTimeInterface ?
					$created->format(\DateTimeInterface::ATOM) :
					(string) $created,
			];
		}, $rows);

		$nextCursor = $hasMore && [] !== $items ? $items[array_key_last($items)]['revisionNumber'] : null;

		return ['items' => $items, 'nextCursor' => $nextCursor];
	}

	/**
	 * Deletes (or counts when $dryRun is true) autosave revisions older than $olderThan.
	 * The database BEFORE DELETE trigger permits deleting only kind='autosave' rows.
	 */
	public function pruneAutosaves(
		\DateTimeImmutable $olderThan,
		?int $siteId = null,
		bool $dryRun = true,
		?DatabaseTableNameResolver $tableNames = null,
	): int {
		$connection = $this->getEntityManager()->getConnection();
		$tableNames ??= new DatabaseTableNameResolver($connection);
		$table = $tableNames->resolve('content_revisions');
		$cutoff = $olderThan->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

		$where = 'kind = :kind AND created_date < :cutoff';
		$params = ['kind' => RevisionKind::Autosave->value, 'cutoff' => $cutoff];
		if (null !== $siteId) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			return (int) $connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params);
		}

		return (int) $connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);
	}
}
