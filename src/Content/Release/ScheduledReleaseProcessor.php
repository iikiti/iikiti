<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\Site;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Processes due scheduled {@see ContentRelease} bundles (`release_status = 'scheduled'`
 * and `release_scheduled_at <= now`) with atomic DBAL lease claiming (`claimed_until`,
 * 5m TTL) and bounded exponential retry backoff (1m, 5m, 15m, 60m; max 5 attempts).
 */
final readonly class ScheduledReleaseProcessor
{
	private const MAX_ATTEMPTS = 5;
	private const BACKOFF_MINUTES = [1, 5, 15, 60];
	private const LEASE_SECONDS = 300;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private ReleasePublisher $publisher,
		private ?ClockInterface $clock = null,
		private ?LoggerInterface $logger = null,
	) {
	}

	/** @return array{published: int, failed: int, skipped: int} */
	public function processDue(?\DateTimeImmutable $now = null, int $limit = 20, bool $dryRun = false): array
	{
		$clock = ($now ?? $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
		$boundedLimit = max(1, min(100, $limit));
		$connection = $this->entityManager->getConnection();
		$objectsTable = $this->tableNames->resolve('object_lookup');
		$execTable = $this->tableNames->resolve('content_release_executions');
		$nowFmt = $clock->format('Y-m-d H:i:sP');

		// Exclude releases that are currently leased, backing off, or halted (>= MAX_ATTEMPTS).
		$rows = $connection->fetchAllAssociative(
			sprintf(
				'SELECT o.id, o.site_id FROM %s o '.
				"WHERE o.type = 'contentrelease' AND o.release_status = 'scheduled' ".
				'AND o.release_scheduled_at IS NOT NULL AND o.release_scheduled_at <= :now '.
				'AND NOT EXISTS ('.
				"  SELECT 1 FROM %s e WHERE e.release_id = o.id AND e.action = 'publish' ".
				'  AND ((e.claimed_until IS NOT NULL AND e.claimed_until > :now) '.
				'    OR e.attempts >= :maxAttempts '.
				'    OR (e.next_retry_at IS NOT NULL AND e.next_retry_at > :now))'.
				') '.
				'ORDER BY o.release_scheduled_at ASC LIMIT :limit',
				$objectsTable,
				$execTable,
			),
			['now' => $nowFmt, 'maxAttempts' => self::MAX_ATTEMPTS, 'limit' => $boundedLimit],
			['limit' => ParameterType::INTEGER],
		);

		if ($dryRun) {
			return ['published' => count($rows), 'failed' => 0, 'skipped' => 0];
		}

		$published = 0;
		$failed = 0;
		$skipped = 0;
		$leaseUntil = $clock->modify(sprintf('+%d seconds', self::LEASE_SECONDS));

		foreach ($rows as $row) {
			if (!$this->entityManager->isOpen()) {
				break;
			}
			$releaseId = (int) $row['id'];
			$siteId = (int) $row['site_id'];

			$leaseId = $this->claimLease($releaseId, $siteId, $clock, $leaseUntil);
			if (null === $leaseId) {
				++$skipped;
				continue;
			}

			$release = $this->entityManager->find(ContentRelease::class, $releaseId);
			$site = $this->entityManager->find(Site::class, $siteId);
			if (!$release instanceof ContentRelease || !$site instanceof Site) {
				$this->recordBackoff($leaseId, $releaseId, $clock, 'Release or site not found.');
				++$failed;
				continue;
			}

			try {
				$this->publisher->publish($release, $site, null, isScheduled: true);
				$this->clearLease($leaseId);
				++$published;
			} catch (\Throwable $e) {
				$this->logger?->error('Scheduled content release publish failed.', ['releaseId' => $releaseId, 'exception' => $e]);
				$this->recordBackoff($leaseId, $releaseId, $clock, $e->getMessage());
				++$failed;
			}
		}

		return ['published' => $published, 'failed' => $failed, 'skipped' => $skipped];
	}

	private function claimLease(int $releaseId, int $siteId, \DateTimeImmutable $now, \DateTimeImmutable $leaseUntil): ?int
	{
		$connection = $this->entityManager->getConnection();
		$execTable = $this->tableNames->resolve('content_release_executions');
		$nowFmt = $now->format('Y-m-d H:i:sP');

		// Atomic check-and-insert under advisory lock keyed by releaseId to prevent concurrent worker overlap.
		$locked = $connection->fetchOne('SELECT pg_try_advisory_lock(:key)', ['key' => 940000000 + $releaseId]);
		if (true !== $locked && 1 !== $locked && 't' !== $locked) {
			return null;
		}

		try {
			$active = $connection->fetchOne(
				sprintf(
					"SELECT 1 FROM %s WHERE release_id = :rid AND action = 'publish' AND (claimed_until > :now OR attempts >= :maxAttempts OR next_retry_at > :now) LIMIT 1",
					$execTable,
				),
				['rid' => $releaseId, 'now' => $nowFmt, 'maxAttempts' => self::MAX_ATTEMPTS],
			);
			if (false !== $active && null !== $active) {
				return null;
			}

			$id = $connection->fetchOne(
				sprintf(
					'INSERT INTO %s (release_id, site_id, action, status, started_at, item_results_json, claimed_until, attempts) '.
					"VALUES (:rid, :sid, 'publish', 'running', :now, '[]'::jsonb, :leaseUntil, 0) RETURNING id",
					$execTable,
				),
				[
					'rid' => $releaseId,
					'sid' => $siteId,
					'now' => $nowFmt,
					'leaseUntil' => $leaseUntil->format('Y-m-d H:i:sP'),
				],
			);

			return false !== $id && null !== $id ? (int) $id : null;
		} finally {
			$connection->executeStatement('SELECT pg_advisory_unlock(:key)', ['key' => 940000000 + $releaseId]);
		}
	}

	private function clearLease(int $leaseId): void
	{
		try {
			$execTable = $this->tableNames->resolve('content_release_executions');
			// Remove the temporary lease row now that ReleasePublisher committed its detailed execution ledger row.
			$this->entityManager->getConnection()->executeStatement(
				sprintf('DELETE FROM %s WHERE id = :id', $execTable),
				['id' => $leaseId],
			);
		} catch (\Throwable) {
		}
	}

	private function recordBackoff(int $leaseId, int $releaseId, \DateTimeImmutable $now, string $error): void
	{
		try {
			$connection = $this->entityManager->getConnection();
			$execTable = $this->tableNames->resolve('content_release_executions');
			$prevAttempts = (int) $connection->fetchOne(
				sprintf("SELECT COALESCE(MAX(attempts), 0) FROM %s WHERE release_id = :rid AND action = 'publish'", $execTable),
				['rid' => $releaseId],
			);
			$nextAttempts = $prevAttempts + 1;
			$backoffMinutes = self::BACKOFF_MINUTES[max(0, min($prevAttempts, count(self::BACKOFF_MINUTES) - 1))];
			$nextRetry = $nextAttempts >= self::MAX_ATTEMPTS ? null : $now->modify(sprintf('+%d minutes', $backoffMinutes));

			$connection->executeStatement(
				sprintf(
					"UPDATE %s SET status = 'failed', error_message = :err, completed_at = :now, claimed_until = NULL, attempts = :attempts, next_retry_at = :nextRetry WHERE id = :id",
					$execTable,
				),
				[
					'id' => $leaseId,
					'err' => mb_substr($error, 0, 2000),
					'now' => $now->format('Y-m-d H:i:sP'),
					'attempts' => $nextAttempts,
					'nextRetry' => $nextRetry?->format('Y-m-d H:i:sP'),
				],
			);
		} catch (\Throwable) {
		}
	}
}
