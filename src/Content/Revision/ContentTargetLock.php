<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use iikiti\CMS\Content\Revision\Target\RevisionTargetProviderInterface;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\DbObject;

/**
 * Serializes read-modify-write cycles on one content target.
 *
 * 1. (no open transaction) ensure the revision partition for "now": partition DDL
 *    takes table locks, so it must autocommit before any row lock is held.
 * 2. open a transaction and lock the canonical `object_identity` row (one row, no view).
 * 3. detach any already-managed copy of the target (and its property rows) and
 *    reload it bypassing the query cache, so every version/hash/number decision
 *    is made on post-lock data.
 */
final readonly class ContentTargetLock
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private RevisionTargetRegistry $targets,
		private SitePartitionManager $partitions,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	/**
	 * @template T
	 *
	 * @param callable(RevisionTargetProviderInterface, DbObject, \DateTimeImmutable): T $callback receives the freshly loaded target and the single "now" (UTC) used for partition and created_date
	 *
	 * @return T|null null when the target type is unavailable or the target does not exist
	 */
	public function run(string $type, int $id, callable $callback): mixed
	{
		$provider = $this->targets->get($type);
		if (null === $provider) {
			return null;
		}

		$connection = $this->entityManager->getConnection();
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if (!$connection->isTransactionActive()) {
			$siteId = $this->canonicalSiteId($connection, $id, false);
			if (null === $siteId) {
				return null;
			}
			$this->partitions->ensurePartition('content_revisions', $siteId, $now);
		}

		return $this->entityManager->wrapInTransaction(function () use ($connection, $provider, $id, $now, $callback): mixed {
			if (null === $this->canonicalSiteId($connection, $id, true)) {
				return null;
			}
			$this->detach($id);
			$target = $provider->load($id);
			if (null === $target) {
				return null;
			}

			return $callback($provider, $target, $now);
		});
	}

	private function canonicalSiteId(Connection $connection, int $id, bool $forUpdate): int|string|null
	{
		$value = $connection->fetchOne(
			sprintf('SELECT site_id FROM %s WHERE id = :id%s', $this->tableNames->resolve('object_identity'), $forUpdate ? ' FOR UPDATE' : ''),
			['id' => $id],
		);

		return false === $value ? null : $value;
	}

	private function detach(int $id): void
	{
		$existing = $this->entityManager->getUnitOfWork()->tryGetById($id, DbObject::class);
		if (!$existing instanceof DbObject) {
			return;
		}

		$properties = $existing->getProperties();
		if (!$properties instanceof PersistentCollection || $properties->isInitialized()) {
			foreach ($properties as $property) {
				$this->entityManager->detach($property);
			}
		}
		$this->entityManager->detach($existing);
	}
}
