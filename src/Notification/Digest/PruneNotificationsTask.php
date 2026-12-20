<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Digest;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Notification\NotificationUnreadCache;

/**
 * Scheduled retention service pruning read/archived notifications older than
 * the retention period (default 90 days) and bumping affected unread revisions.
 */
final readonly class PruneNotificationsTask
{
	public function __construct(
		private Connection $connection,
		private NotificationUnreadCache $unreadCache,
		private ?AuditRecorder $auditRecorder = null,
		private ?DatabaseTableNameResolver $tableNames = null,
	) {
	}

	public function prune(int $retentionDays = 90): int
	{
		$days = max(7, min(3650, $retentionDays));
		$cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->
			modify('-'.$days.' days')->
			format('Y-m-d H:i:sP');

		$sql = <<<'SQL'
				DELETE FROM notifications
				WHERE created_at < :cutoff
					AND (read_at IS NOT NULL OR archived_at IS NOT NULL)
				RETURNING recipient_user_id
			SQL;
		/** @var list<array{recipient_user_id:int|string}> $deleted */
		$deleted = $this->connection->fetchAllAssociative(
			null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql,
			['cutoff' => $cutoff],
		);

		$userIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['recipient_user_id'], $deleted)));
		if ([] !== $userIds) {
			$this->unreadCache->bumpMany($userIds);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Pruned %d notifications older than %d days', count($deleted), $days),
			action: 'notifications_pruned',
			objectType: 'Notification',
			siteId: 0,
			actorType: 'system',
		);

		return count($deleted);
	}
}
