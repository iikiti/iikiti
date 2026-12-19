<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\WebPush;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\ErasureStrategy;
use iikiti\Extension\WebPush\Privacy\WebPushDataSubjectContributor;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class WebPushDsarIntegrationTest extends KernelTestCase
{
	public function testExportAndErasureAreScopedBySiteIdAndReturnJsonTopics(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var Connection $connection */
		$connection = $container->get(Connection::class);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = $container->get(DatabaseTableNameResolver::class);
		/** @var WebPushDataSubjectContributor $contributor */
		$contributor = $container->get(WebPushDataSubjectContributor::class);

		$siteA = 987_654_011;
		$siteB = 987_654_012;
		$subsTable = $tableNames->resolve('web_push_subscriptions');
		$topicsTable = $tableNames->resolve('web_push_topics');
		$subTopicsTable = $tableNames->resolve('web_push_subscription_topics');

		// Find an existing user_id from object_identity/objects to satisfy FK.
		$userId = $connection->fetchOne(sprintf('SELECT id FROM %s WHERE type = \'user\' LIMIT 1', $tableNames->resolve('object_lookup')));
		if (false === $userId || null === $userId) {
			self::markTestSkipped('No user row available in test DB.');
		}
		$userId = (int) $userId;

		$subA = null;
		$subB = null;
		$topicA = null;

		try {
			$topicA = (int) $connection->fetchOne(
				sprintf(
					'INSERT INTO %s (site_id, slug, name, consent_category, is_default, auto_publish_content_types, enabled, created_at, updated_at)
					 VALUES (:siteId, \'dsar-news\', \'DSAR News\', \'marketing\', FALSE, CAST(\'[]\' AS jsonb), TRUE, NOW(), NOW())
					 RETURNING id',
					$topicsTable,
				),
				['siteId' => $siteA],
			);

			$subA = (int) $connection->fetchOne(
				sprintf(
					'INSERT INTO %s (site_id, user_id, endpoint, endpoint_hash, p256dh, auth_token_encrypted, content_encoding, consent_categories, tags, status, failure_count, created_at, updated_at)
					 VALUES (:siteId, :userId, \'https://push.example.com/a\', :h, \'pk-a\', \'auth-a\', \'aes128gcm\', CAST(\'["marketing"]\' AS jsonb), CAST(\'[]\' AS jsonb), \'active\', 0, NOW(), NOW())
					 RETURNING id',
					$subsTable,
				),
				['siteId' => $siteA, 'userId' => $userId, 'h' => hash('sha256', 'dsar-a-'.$siteA)],
			);
			$subB = (int) $connection->fetchOne(
				sprintf(
					'INSERT INTO %s (site_id, user_id, endpoint, endpoint_hash, p256dh, auth_token_encrypted, content_encoding, consent_categories, tags, status, failure_count, created_at, updated_at)
					 VALUES (:siteId, :userId, \'https://push.example.com/b\', :h, \'pk-b\', \'auth-b\', \'aes128gcm\', CAST(\'["marketing"]\' AS jsonb), CAST(\'[]\' AS jsonb), \'active\', 0, NOW(), NOW())
					 RETURNING id',
					$subsTable,
				),
				['siteId' => $siteB, 'userId' => $userId, 'h' => hash('sha256', 'dsar-b-'.$siteB)],
			);

			$connection->executeStatement(
				sprintf('INSERT INTO %s (subscription_id, topic_id, created_at) VALUES (:sid, :tid, NOW())', $subTopicsTable),
				['sid' => $subA, 'tid' => $topicA],
			);

			$subject = new DataSubjectIdentifier(userId: $userId, email: null, subjectId: null, siteId: $siteA);
			$export = $contributor->exportSubjectData($subject, new DataSubjectExportContext(siteId: $siteA));

			self::assertSame(1, $export->recordCount);
			$record = $export->records[WebPushDataSubjectContributor::CATEGORY_SUBSCRIPTIONS][0];
			self::assertSame($siteA, $record['site_id']);
			self::assertSame(['dsar-news'], $record['topics']);
			self::assertArrayNotHasKey('endpoint', $record);
			self::assertArrayNotHasKey('p256dh', $record);

			// Site-scoped erasure affects ONLY site A, leaving site B intact.
			$erasure = $contributor->eraseSubjectData(
				$subject,
				new DataSubjectErasureContext(strategy: ErasureStrategy::ANONYMIZE, allowLegalHoldOverride: false, siteId: $siteA, requestUuid: '00000000-0000-4000-8000-000000000002'),
			);
			self::assertSame(1, $erasure->affectedCount);

			$statusA = $connection->fetchOne(sprintf('SELECT status FROM %s WHERE id = :id', $subsTable), ['id' => $subA]);
			$statusB = $connection->fetchOne(sprintf('SELECT status FROM %s WHERE id = :id', $subsTable), ['id' => $subB]);
			self::assertSame('revoked', $statusA);
			self::assertSame('active', $statusB);
		} finally {
			if (null !== $subA) {
				$connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $subsTable), ['id' => $subA]);
			}
			if (null !== $subB) {
				$connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $subsTable), ['id' => $subB]);
			}
			if (null !== $topicA) {
				$connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $topicsTable), ['id' => $topicA]);
			}
		}
	}
}
