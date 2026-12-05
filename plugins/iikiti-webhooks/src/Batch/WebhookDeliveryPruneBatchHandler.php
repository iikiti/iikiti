<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Batch;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\Webhooks\Entity\WebhookSubscription;
use iikiti\Extension\Webhooks\Repository\WebhookSubscriptionRepository;
use iikiti\Extension\Webhooks\Service\WebhookSecretStore;

final readonly class WebhookDeliveryPruneBatchHandler implements BatchMessageHandlerInterface
{
	private const BATCH_SIZE = 5000;

	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private WebhookSubscriptionRepository $subscriptions,
		private WebhookSecretStore $secretStore,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return WebhookDeliveryPruneTaskProvider::MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$payload = $message->payload;
		$days = isset($payload['retentionDays']) && is_int($payload['retentionDays']) ?
			max(1, min(365, $payload['retentionDays'])) :
			WebhookDeliveryPruneTaskProvider::DEFAULT_RETENTION_DAYS;
		$siteId = isset($payload['siteId']) && is_numeric($payload['siteId']) ? (int) $payload['siteId'] : null;

		$this->pruneDeliveries($days, $siteId);
		$this->clearExpiredPreviousSecrets($siteId);
	}

	public function pruneDeliveries(int $retentionDays = WebhookDeliveryPruneTaskProvider::DEFAULT_RETENTION_DAYS, ?int $siteId = null): int
	{
		$days = max(1, min(365, $retentionDays));
		$cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d days', $days));
		$deliveriesTable = $this->tableNames->resolve('webhook_deliveries');

		$totalDeleted = 0;
		do {
			if (null !== $siteId && $siteId > 0) {
				$deleted = (int) $this->connection->executeStatement(
					sprintf(
						'DELETE FROM %s WHERE id IN (
							SELECT id FROM %s
							WHERE site_id = :siteId
							  AND status IN (\'succeeded\', \'dead_letter\', \'cancelled\')
							  AND created_at < :cutoff
							LIMIT :limit
						)',
						$deliveriesTable,
						$deliveriesTable,
					),
					[
						'siteId' => $siteId,
						'cutoff' => $cutoff->format('Y-m-d H:i:sP'),
						'limit' => self::BATCH_SIZE,
					],
					[
						'siteId' => ParameterType::INTEGER,
						'limit' => ParameterType::INTEGER,
					],
				);
			} else {
				$deleted = (int) $this->connection->executeStatement(
					sprintf(
						'DELETE FROM %s WHERE id IN (
							SELECT id FROM %s
							WHERE status IN (\'succeeded\', \'dead_letter\', \'cancelled\')
							  AND created_at < :cutoff
							LIMIT :limit
						)',
						$deliveriesTable,
						$deliveriesTable,
					),
					[
						'cutoff' => $cutoff->format('Y-m-d H:i:sP'),
						'limit' => self::BATCH_SIZE,
					],
					[
						'limit' => ParameterType::INTEGER,
					],
				);
			}
			$totalDeleted += $deleted;
		} while ($deleted >= self::BATCH_SIZE);

		return $totalDeleted;
	}

	public function clearExpiredPreviousSecrets(?int $siteId = null): int
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$qb = $this->subscriptions->createQueryBuilder('s')->
			andWhere('s.previousSecretExpiresAt IS NOT NULL')->
			andWhere('s.previousSecretExpiresAt <= :now')->
			setParameter('now', $now);

		if (null !== $siteId && $siteId > 0) {
			$qb->andWhere('s.siteId = :siteId')->setParameter('siteId', $siteId);
		}

		/** @var list<WebhookSubscription> $expired */
		$expired = $qb->getQuery()->getResult();
		$cleared = 0;
		foreach ($expired as $sub) {
			$site = $this->entityManager->find(Site::class, $sub->getSiteId());
			if ($site instanceof Site && $this->secretStore->clearExpiredPreviousSecret($site, $sub)) {
				++$cleared;
			}
		}

		if ($cleared > 0) {
			$this->auditRecorder?->record(
				summary: sprintf('Cleared expired previous signing secret(s) on %d webhook subscription(s)', $cleared),
				action: 'webhook_secret_rotated',
				objectType: 'webhook_subscriptions',
				details: ['cleared_count' => $cleared],
				siteId: null !== $siteId && $siteId > 0 ? $siteId : null,
				actorType: 'system',
			);
		}

		return $cleared;
	}
}
