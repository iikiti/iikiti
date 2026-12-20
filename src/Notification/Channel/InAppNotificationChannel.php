<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Channel;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Notification\Notification;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Notification\NotificationChannelInterface;
use iikiti\CMS\Notification\NotificationDeliveryResult;
use iikiti\CMS\Notification\NotificationMessage;
use iikiti\CMS\Notification\NotificationUnreadCache;

/**
 * Persists notifications into the standalone `notifications` table using DBAL
 * `INSERT ... ON CONFLICT DO NOTHING` so concurrent duplicates never throw a
 * unique-constraint exception that closes Doctrine's EntityManager.
 */
final readonly class InAppNotificationChannel implements NotificationChannelInterface
{
	public function __construct(
		private Connection $connection,
		private NotificationUnreadCache $unreadCache,
		private ?DatabaseTableNameResolver $tableNames = null,
	) {
	}

	public function getKey(): string
	{
		return 'in_app';
	}

	public function getLabel(): string
	{
		return 'In-App';
	}

	public function supportsDigest(): bool
	{
		return false;
	}

	public function isAvailableForSite(?Site $site): bool
	{
		return true;
	}

	public function deliver(NotificationMessage $message, User $recipient, ?Notification $storedNotification = null): NotificationDeliveryResult
	{
		if ($storedNotification instanceof Notification && null !== $storedNotification->getId()) {
			return new NotificationDeliveryResult(true, $this->getKey(), 'already_stored', $storedNotification->getId());
		}

		$recipientId = (int) ($recipient->getId() ?? 0);
		if ($recipientId < 1) {
			return new NotificationDeliveryResult(false, $this->getKey(), 'invalid_recipient');
		}

		$id = $this->insertIdempotent($message, $recipientId);
		if (null === $id) {
			return new NotificationDeliveryResult(false, $this->getKey(), 'duplicate');
		}

		$this->unreadCache->bump($recipientId);

		return new NotificationDeliveryResult(true, $this->getKey(), null, $id);
	}

	/**
	 * Atomically inserts a notification row and returns its ID, or `null` if
	 * suppressed by the partial unique `(recipient_user_id, dedupe_key)` index.
	 */
	public function insertIdempotent(NotificationMessage $message, int $recipientUserId, bool $inAppVisible = true): ?int
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$title = mb_substr($message->title, 0, 255);
		$payload = json_encode($message->payload, JSON_THROW_ON_ERROR);

		if (null !== $message->dedupeKey && '' !== $message->dedupeKey) {
			$sql = <<<'SQL'
					INSERT INTO notifications (
						recipient_user_id, site_id, category, severity, title, body,
						action_url, entity_type, entity_id, actor_user_id, payload, dedupe_key, in_app_visible, created_at
					) VALUES (
						:recipient_user_id, :site_id, :category, :severity, :title, :body,
						:action_url, :entity_type, :entity_id, :actor_user_id, CAST(:payload AS JSONB), :dedupe_key, :in_app_visible, :created_at
					)
					ON CONFLICT (recipient_user_id, dedupe_key) WHERE dedupe_key IS NOT NULL DO NOTHING
					RETURNING id
				SQL;
			$row = $this->connection->fetchOne(
				null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql,
				[
					'recipient_user_id' => $recipientUserId,
					'site_id' => $message->siteId,
					'category' => $message->category,
					'severity' => $message->severity->value,
					'title' => $title,
					'body' => $message->body,
					'action_url' => $message->actionUrl,
					'entity_type' => $message->entityType,
					'entity_id' => $message->entityId,
					'actor_user_id' => $message->actorUserId,
					'payload' => $payload,
					'dedupe_key' => mb_substr($message->dedupeKey, 0, 191),
					'in_app_visible' => $inAppVisible,
					'created_at' => $now,
				],
				['in_app_visible' => \Doctrine\DBAL\ParameterType::BOOLEAN],
			);

			return false !== $row && null !== $row ? (int) $row : null;
		}

		$sql = <<<'SQL'
				INSERT INTO notifications (
					recipient_user_id, site_id, category, severity, title, body,
					action_url, entity_type, entity_id, actor_user_id, payload, dedupe_key, in_app_visible, created_at
				) VALUES (
					:recipient_user_id, :site_id, :category, :severity, :title, :body,
					:action_url, :entity_type, :entity_id, :actor_user_id, CAST(:payload AS JSONB), NULL, :in_app_visible, :created_at
				)
				RETURNING id
			SQL;
		$row = $this->connection->fetchOne(
			null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql,
			[
				'recipient_user_id' => $recipientUserId,
				'site_id' => $message->siteId,
				'category' => $message->category,
				'severity' => $message->severity->value,
				'title' => $title,
				'body' => $message->body,
				'action_url' => $message->actionUrl,
				'entity_type' => $message->entityType,
				'entity_id' => $message->entityId,
				'actor_user_id' => $message->actorUserId,
				'payload' => $payload,
				'in_app_visible' => $inAppVisible,
				'created_at' => $now,
			],
			['in_app_visible' => \Doctrine\DBAL\ParameterType::BOOLEAN],
		);

		return false !== $row && null !== $row ? (int) $row : null;
	}
}
