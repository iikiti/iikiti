<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\WebPush;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\WebPush\Message\DispatchWebPushCampaignMessage;
use iikiti\Extension\WebPush\MessageHandler\DispatchWebPushCampaignHandler;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class WebPushFanoutIntegrationTest extends KernelTestCase
{
	public function testFanoutUsesJsonbExistsFunctionsAndCompletesZeroRecipientCampaign(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var Connection $connection */
		$connection = $container->get(Connection::class);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = $container->get(DatabaseTableNameResolver::class);

		$testSiteId = 987_654_002;
		$campaignsTable = $tableNames->resolve('web_push_campaigns');
		$subsTable = $tableNames->resolve('web_push_subscriptions');
		$deliveriesTable = $tableNames->resolve('web_push_deliveries');

		$dispatched = [];
		$bus = new class($dispatched) implements MessageBusInterface {
			/** @param list<object> $dispatched */
			public function __construct(private array &$dispatched)
			{
			}

			public function dispatch(object $message, array $stamps = []): Envelope
			{
				$this->dispatched[] = $message;

				return new Envelope($message);
			}
		};

		$handler = new DispatchWebPushCampaignHandler($connection, $tableNames, $bus);

		try {
			$campaignId = (int) $connection->fetchOne(
				sprintf(
					'INSERT INTO %s (site_id, title, body, click_url, actions_json, ttl_seconds, urgency, consent_category, target_topic_ids, segment_rules, source_type, status, total_targeted, sent_count, failed_count, expired_count, click_count, created_at, updated_at)
					 VALUES (:siteId, \'Test\', \'Body\', \'/\', CAST(\'[]\' AS jsonb), 3600, \'normal\', \'marketing\', CAST(\'[]\' AS jsonb), CAST(:rules AS jsonb), \'manual\', \'queued\', 0, 0, 0, 0, 0, NOW(), NOW())
					 RETURNING id',
					$campaignsTable,
				),
				[
					'siteId' => $testSiteId,
					'rules' => json_encode(['tags' => ['vip', 'beta']], JSON_THROW_ON_ERROR),
				],
			);

			// Exercises jsonb_exists + jsonb_exists_any + 0-recipient completion.
			$handler(new DispatchWebPushCampaignMessage($campaignId, $testSiteId));

			$row = $connection->fetchAssociative(
				sprintf('SELECT status, total_targeted, fanout_completed_at, completed_at FROM %s WHERE id = :id', $campaignsTable),
				['id' => $campaignId],
			);
			self::assertIsArray($row);
			self::assertSame('sent', $row['status']);
			self::assertSame(0, (int) $row['total_targeted']);
			self::assertNotNull($row['fanout_completed_at']);
			self::assertNotNull($row['completed_at']);
			self::assertSame([], $dispatched);

			// Insert one matching subscription and one non-matching subscription.
			$subMatchId = (int) $connection->fetchOne(
				sprintf(
					'INSERT INTO %s (site_id, endpoint, endpoint_hash, p256dh, auth_token_encrypted, content_encoding, consent_categories, tags, status, failure_count, created_at, updated_at)
					 VALUES (:siteId, \'https://push.example.com/1\', :h1, \'p1\', \'a1\', \'aes128gcm\', CAST(\'["marketing"]\' AS jsonb), CAST(\'["vip"]\' AS jsonb), \'active\', 0, NOW(), NOW())
					 RETURNING id',
					$subsTable,
				),
				['siteId' => $testSiteId, 'h1' => hash('sha256', 'ep1-'.$testSiteId)],
			);
			$connection->executeStatement(
				sprintf(
					'INSERT INTO %s (site_id, endpoint, endpoint_hash, p256dh, auth_token_encrypted, content_encoding, consent_categories, tags, status, failure_count, created_at, updated_at)
					 VALUES (:siteId, \'https://push.example.com/2\', :h2, \'p2\', \'a2\', \'aes128gcm\', CAST(\'["functional"]\' AS jsonb), CAST(\'["vip"]\' AS jsonb), \'active\', 0, NOW(), NOW())',
					$subsTable,
				),
				['siteId' => $testSiteId, 'h2' => hash('sha256', 'ep2-'.$testSiteId)],
			);

			$campaignId2 = (int) $connection->fetchOne(
				sprintf(
					'INSERT INTO %s (site_id, title, body, click_url, actions_json, ttl_seconds, urgency, consent_category, target_topic_ids, segment_rules, source_type, status, total_targeted, sent_count, failed_count, expired_count, click_count, created_at, updated_at)
					 VALUES (:siteId, \'Test2\', \'Body2\', \'/\', CAST(\'[]\' AS jsonb), 3600, \'normal\', \'marketing\', CAST(\'[]\' AS jsonb), CAST(:rules AS jsonb), \'manual\', \'queued\', 0, 0, 0, 0, 0, NOW(), NOW())
					 RETURNING id',
					$campaignsTable,
				),
				[
					'siteId' => $testSiteId,
					'rules' => json_encode(['tags' => ['vip']], JSON_THROW_ON_ERROR),
				],
			);

			$handler(new DispatchWebPushCampaignMessage($campaignId2, $testSiteId));
			$targetSubIds = $connection->fetchFirstColumn(
				sprintf('SELECT subscription_id FROM %s WHERE campaign_id = :cid', $deliveriesTable),
				['cid' => $campaignId2],
			);
			self::assertSame([$subMatchId], array_map('intval', $targetSubIds));
			self::assertCount(1, $dispatched);

			// Re-running handler is idempotent (campaign already sending).
			$handler(new DispatchWebPushCampaignMessage($campaignId2, $testSiteId));
			self::assertCount(1, $dispatched);
		} finally {
			$connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id = :siteId', $deliveriesTable), ['siteId' => $testSiteId]);
			$connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id = :siteId', $campaignsTable), ['siteId' => $testSiteId]);
			$connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id = :siteId', $subsTable), ['siteId' => $testSiteId]);
		}
	}
}
