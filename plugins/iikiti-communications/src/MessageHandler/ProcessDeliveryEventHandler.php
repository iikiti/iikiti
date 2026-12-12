<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\Communications\Entity\CommMessage;
use iikiti\Extension\Communications\Entity\CommMessageEvent;
use iikiti\Extension\Communications\Message\ProcessDeliveryEventMessage;
use iikiti\Extension\Communications\Service\EmailHasher;
use iikiti\Extension\Communications\Webhook\DeliveryWebhookEvent;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessDeliveryEventHandler
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EmailHasher $emailHasher,
	) {
	}

	public function __invoke(ProcessDeliveryEventMessage $message): void
	{
		$commMessage = null;
		if (null !== $message->providerMessageId && '' !== $message->providerMessageId) {
			$commMessage = $this->entityManager->getRepository(CommMessage::class)->findOneBy([
				'transportId' => $message->transportId,
				'providerMessageId' => $message->providerMessageId,
			]);
		}

		$resolvedSiteId = $commMessage instanceof CommMessage ? $commMessage->getSiteId() : null;
		$event = new CommMessageEvent(
			type: $message->eventType,
			siteId: $resolvedSiteId,
			messageId: $commMessage?->getId(),
			transportId: $message->transportId,
			occurredAt: new \DateTimeImmutable('@'.$message->occurredAtTimestamp),
			meta: $message->meta,
		);
		$this->entityManager->persist($event);

		if ($commMessage instanceof CommMessage) {
			$newStatus = match ($message->eventType) {
				DeliveryWebhookEvent::TYPE_DELIVERED => CommMessage::STATUS_DELIVERED,
				DeliveryWebhookEvent::TYPE_BOUNCE_HARD, DeliveryWebhookEvent::TYPE_BOUNCE_SOFT => CommMessage::STATUS_BOUNCED,
				DeliveryWebhookEvent::TYPE_COMPLAINT => CommMessage::STATUS_COMPLAINED,
				default => null,
			};
			if (null !== $newStatus) {
				$commMessage->setStatus($newStatus);
			}
		}

		$this->entityManager->flush();

		// Tenant-scoped suppression & complaint unsubscribe
		$suppressionSiteId = $resolvedSiteId ?? ($message->transportSiteId > 0 ? $message->transportSiteId : null);
		$isSuppressible = in_array($message->eventType, [DeliveryWebhookEvent::TYPE_BOUNCE_HARD, DeliveryWebhookEvent::TYPE_COMPLAINT], true);

		if ($isSuppressible && null !== $suppressionSiteId) {
			$emailHash = $commMessage instanceof CommMessage ?
				$commMessage->getRecipientHash() :
				(null !== $message->recipientEmail && '' !== trim($message->recipientEmail) ?
					$this->emailHasher->hash($message->recipientEmail) :
					null);

			if (null !== $emailHash) {
				$supTable = $this->tableNames->resolve('comm_suppressions');
				$this->connection->executeStatement(
					sprintf(
						'INSERT INTO %s (site_id, email_hash, reason, source, created_at) VALUES (:siteId, :hash, :reason, \'webhook\', NOW())
						 ON CONFLICT (site_id, email_hash) DO UPDATE SET reason = EXCLUDED.reason',
						$supTable,
					),
					[
						'siteId' => $suppressionSiteId,
						'hash' => $emailHash,
						'reason' => $message->eventType,
					],
				);

				if (DeliveryWebhookEvent::TYPE_COMPLAINT === $message->eventType) {
					$subTable = $this->tableNames->resolve('comm_subscribers');
					$memTable = $this->tableNames->resolve('comm_list_memberships');
					$this->connection->executeStatement(
						sprintf(
							'UPDATE %s SET status = \'unsubscribed\', unsubscribed_at = NOW()
							 WHERE subscriber_id IN (SELECT id FROM %s WHERE site_id = :siteId AND email_hash = :hash)
							   AND status != \'unsubscribed\'',
							$memTable,
							$subTable,
						),
						['siteId' => $suppressionSiteId, 'hash' => $emailHash],
					);
				}
			}
		}
	}
}
