<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Privacy;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Notification\NotificationUnreadCache;
use iikiti\CMS\Privacy\DataSubjectCategoryDescriptor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureOutcome;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\RetentionPruneResult;

/**
 * Site-scoped DSAR export, erasure, and retention contributor for the Notification Center.
 */
final readonly class NotificationDataSubjectContributor implements DataSubjectContributorInterface
{
	public function __construct(
		private Connection $connection,
		private NotificationUnreadCache $unreadCache,
		private ?DatabaseTableNameResolver $tableNames = null,
	) {
	}

	public function getContributorKey(): string
	{
		return 'core.notifications';
	}

	public function getPluginSlug(): string
	{
		return 'core';
	}

	public function getLabel(): string
	{
		return 'In-App Notifications & Digest Preferences';
	}

	public function getExecutionPriority(): int
	{
		return 10;
	}

	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'core.notifications.inbox',
				label: 'Notifications & Digest Preferences',
				description: 'In-app notifications, digest queue items, and per-user notification preferences.',
				defaultRetentionDays: 90,
			),
		];
	}

	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		$userId = $subject->userId;
		if (null === $userId || $userId < 1) {
			return DataSubjectExportResult::empty($this->getContributorKey(), $this->getPluginSlug());
		}

		$q = fn (string $sql): string => null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql;
		$limit = max(1, min(10000, $context->maxRecordsPerCategory));
		$params = ['userId' => $userId, 'limit' => $limit];
		$types = ['limit' => \Doctrine\DBAL\ParameterType::INTEGER];
		$siteClause = '';
		if ($context->siteId > 0) {
			$siteClause = ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$notifications = $this->connection->fetchAllAssociative(
			$q('SELECT id, site_id, category, severity, title, body, action_url, entity_type, entity_id, in_app_visible, read_at, archived_at, created_at FROM notifications WHERE recipient_user_id = :userId'.$siteClause.' ORDER BY id ASC LIMIT :limit'),
			$params,
			$types,
		);
		$preferences = $this->connection->fetchAllAssociative(
			$q('SELECT id, site_id, category, channel, cadence, digest_hour_local, digest_day_of_week, updated_at FROM user_notification_preferences WHERE user_id = :userId'.$siteClause.' ORDER BY id ASC LIMIT :limit'),
			$params,
			$types,
		);
		$digestItems = $this->connection->fetchAllAssociative(
			$q('SELECT id, notification_id, site_id, channel, cadence, scheduled_for, sent_at, created_at FROM notification_digest_items WHERE recipient_user_id = :userId'.$siteClause.' ORDER BY id ASC LIMIT :limit'),
			$params,
			$types,
		);

		return new DataSubjectExportResult(
			contributorKey: $this->getContributorKey(),
			pluginSlug: $this->getPluginSlug(),
			records: [
				'notifications' => $notifications,
				'preferences' => $preferences,
				'digest_items' => $digestItems,
			],
			recordCount: count($notifications) + count($preferences) + count($digestItems),
		);
	}

	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		$userId = $subject->userId;
		if (null === $userId || $userId < 1) {
			return DataSubjectErasureResult::noData($this->getContributorKey(), $this->getPluginSlug());
		}

		$q = fn (string $sql): string => null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql;
		$params = ['userId' => $userId];
		$siteClause = '';
		if ($context->siteId > 0) {
			$siteClause = ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$deletedDigest = (int) $this->connection->executeStatement(
			$q('DELETE FROM notification_digest_items WHERE recipient_user_id = :userId'.$siteClause),
			$params,
		);
		$deletedNotifs = (int) $this->connection->executeStatement(
			$q('DELETE FROM notifications WHERE recipient_user_id = :userId'.$siteClause),
			$params,
		);
		$deletedPrefs = (int) $this->connection->executeStatement(
			$q('DELETE FROM user_notification_preferences WHERE user_id = :userId'.$siteClause),
			$params,
		);
		$anonymizedActor = (int) $this->connection->executeStatement(
			$q('UPDATE notifications SET actor_user_id = NULL WHERE actor_user_id = :userId'.$siteClause),
			$params,
		);

		$this->unreadCache->bump($userId);
		$totalDeleted = $deletedDigest + $deletedNotifs + $deletedPrefs;

		return new DataSubjectErasureResult(
			contributorKey: $this->getContributorKey(),
			pluginSlug: $this->getPluginSlug(),
			outcome: ($totalDeleted + $anonymizedActor) > 0 ?
				DataSubjectErasureOutcome::ERASED :
				DataSubjectErasureOutcome::NO_DATA,
			affectedCount: $totalDeleted + $anonymizedActor,
			details: [
				'deletedDigestItems' => $deletedDigest,
				'deletedNotifications' => $deletedNotifs,
				'deletedPreferences' => $deletedPrefs,
				'anonymizedActorRefs' => $anonymizedActor,
			],
		);
	}

	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		$cutoffStr = $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$params = ['cutoff' => $cutoffStr];
		$siteClause = '';
		if (null !== $siteId && $siteId > 0) {
			$siteClause = ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		$q = fn (string $sql): string => null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql;

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(
				$q('SELECT COUNT(*) FROM notifications WHERE created_at < :cutoff AND (read_at IS NOT NULL OR archived_at IS NOT NULL)'.$siteClause),
				$params,
			);

			return new RetentionPruneResult(
				contributorKey: $this->getContributorKey(),
				pluginSlug: $this->getPluginSlug(),
				categoryKey: $categoryKey,
				deletedCount: $count,
				dryRun: true,
			);
		}

		/** @var list<int|string> $affectedUsers */
		$affectedUsers = $this->connection->fetchFirstColumn(
			$q('WITH d AS (DELETE FROM notifications WHERE created_at < :cutoff AND (read_at IS NOT NULL OR archived_at IS NOT NULL)'.$siteClause.' RETURNING recipient_user_id) SELECT recipient_user_id FROM d'),
			$params,
		);
		$userIds = array_values(array_unique(array_map(static fn (int|string $id): int => (int) $id, $affectedUsers)));
		if ([] !== $userIds) {
			$this->unreadCache->bumpMany($userIds);
		}

		return new RetentionPruneResult(
			contributorKey: $this->getContributorKey(),
			pluginSlug: $this->getPluginSlug(),
			categoryKey: $categoryKey,
			deletedCount: count($affectedUsers),
			dryRun: false,
		);
	}
}
