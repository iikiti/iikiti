<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Scheduler;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\Extension\WebPush\Message\DispatchWebPushCampaignMessage;
use iikiti\Extension\WebPush\MessageHandler\DeliverWebPushBatchHandler;
use iikiti\Extension\WebPush\MessageHandler\DispatchWebPushCampaignHandler;
use iikiti\Extension\WebPush\Privacy\WebPushDataSubjectContributor;
use iikiti\Extension\WebPush\Settings\WebPushSettingsSchemaProvider;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

final readonly class WebPushMaintenanceHandler
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private MessageBusInterface $messageBus,
		private WebPushDataSubjectContributor $dataSubjectContributor,
		private SettingsManager $settingsManager,
	) {
	}

	#[AsPeriodicTask('5 minutes', schedule: 'default')]
	public function promoteScheduledCampaigns(): int
	{
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'UPDATE %s
				 SET status = \'queued\', updated_at = NOW()
				 WHERE status = \'scheduled\' AND scheduled_at IS NOT NULL AND scheduled_at <= NOW()
				 RETURNING id, site_id',
				$this->tableNames->resolve('web_push_campaigns'),
			),
		);

		foreach ($rows as $row) {
			$this->messageBus->dispatch(new DispatchWebPushCampaignMessage((int) $row['id'], (int) $row['site_id']));
		}

		$this->reapStaleSendingDeliveries();

		return count($rows);
	}

	/**
	 * Reaps delivery rows stuck in 'sending' for >15 minutes (e.g., after a worker crash).
	 */
	public function reapStaleSendingDeliveries(): int
	{
		$deliveriesTable = $this->tableNames->resolve('web_push_deliveries');
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'UPDATE %s
				 SET status = CASE WHEN attempt_count < :maxAttempts THEN \'retrying\' ELSE \'failed\' END,
				     error_excerpt = COALESCE(error_excerpt, \'Reaped stale sending delivery.\')
				 WHERE status = \'sending\' AND created_at < NOW() - INTERVAL \'15 minutes\'
				 RETURNING campaign_id',
				$deliveriesTable,
			),
			['maxAttempts' => DeliverWebPushBatchHandler::MAX_ATTEMPTS],
		);

		$campaignIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['campaign_id'], $rows)));
		foreach ($campaignIds as $campaignId) {
			DispatchWebPushCampaignHandler::tryCompleteCampaign($this->connection, $this->tableNames, $campaignId);
		}

		return count($rows);
	}

	#[AsPeriodicTask('1 day', schedule: 'default')]
	public function pruneExpiredRecords(?int $overrideRetentionDays = null): int
	{
		if (null !== $overrideRetentionDays) {
			$cutoff = new \DateTimeImmutable(sprintf('-%d days', max(7, $overrideRetentionDays)), new \DateTimeZone('UTC'));

			return $this->dataSubjectContributor->pruneExpiredData(
				WebPushDataSubjectContributor::CATEGORY_SUBSCRIPTIONS,
				$cutoff,
				null,
				false,
			)->deletedCount;
		}

		$subsTable = $this->tableNames->resolve('web_push_subscriptions');
		$deliveriesTable = $this->tableNames->resolve('web_push_deliveries');
		$siteRows = $this->connection->fetchFirstColumn(
			sprintf('SELECT DISTINCT site_id FROM %s UNION SELECT DISTINCT site_id FROM %s', $subsTable, $deliveriesTable),
		);

		$totalDeleted = 0;
		foreach ($siteRows as $rawSiteId) {
			$siteId = (int) $rawSiteId;
			$settings = $this->settingsManager->read(SettingsScope::Site, $siteId, WebPushSettingsSchemaProvider::NAMESPACE);
			$days = (int) ($settings['values']['retentionDays'] ?? 90);
			$cutoff = new \DateTimeImmutable(sprintf('-%d days', max(7, $days)), new \DateTimeZone('UTC'));
			$totalDeleted += $this->dataSubjectContributor->pruneExpiredData(
				WebPushDataSubjectContributor::CATEGORY_SUBSCRIPTIONS,
				$cutoff,
				$siteId,
				false,
			)->deletedCount;
		}

		return $totalDeleted;
	}
}
