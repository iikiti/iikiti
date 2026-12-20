<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Notification;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Notification\NotificationDispatcher;
use iikiti\CMS\Notification\NotificationMessage;
use iikiti\CMS\Notification\NotificationSeverity;
use iikiti\CMS\Notification\Pipeline\NotificationPipelineContextLinkProvider;
use iikiti\CMS\Notification\Privacy\NotificationDataSubjectContributor;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\ErasureStrategy;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class NotificationApiIntegrationTest extends WebTestCase
{
	public function testNotificationLifecycleIsolationEtagPreferencesAndDsar(): void
	{
		$client = self::createClient();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var Connection $conn */
		$conn = $container->get(Connection::class);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = $container->get(DatabaseTableNameResolver::class);
		/** @var NotificationDispatcher $dispatcher */
		$dispatcher = $container->get(NotificationDispatcher::class);
		/** @var NotificationDataSubjectContributor $dsar */
		$dsar = $container->get(NotificationDataSubjectContributor::class);

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$suffix = bin2hex(random_bytes(4));
		$userA = new User();
		$userA->setSiteId(0);
		$userA->setCreatorId(0);
		$userA->setCreatedDate($now);
		$userA->setProperties(new ArrayCollection());
		$userA->setProperty('username', 'notif-a-'.$suffix);
		$userA->setProperty('email', 'notif-a-'.$suffix.'@example.test');
		$userA->setProperty('password', password_hash('Secret123!', PASSWORD_BCRYPT, ['cost' => 4]));
		$userA->setProperty('roles', [0 => ['ROLE_USER']]);

		$userB = new User();
		$userB->setSiteId(0);
		$userB->setCreatorId(0);
		$userB->setCreatedDate($now);
		$userB->setProperties(new ArrayCollection());
		$userB->setProperty('username', 'notif-b-'.$suffix);
		$userB->setProperty('email', 'notif-b-'.$suffix.'@example.test');
		$userB->setProperty('password', password_hash('Secret123!', PASSWORD_BCRYPT, ['cost' => 4]));
		$userB->setProperty('roles', [0 => ['ROLE_USER']]);

		$em->persist($userA);
		$em->persist($userB);
		$em->flush();

		$userAId = (int) $userA->getId();
		$userBId = (int) $userB->getId();

		$tokenARaw = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$tokenA = new ApiToken();
		$tokenA->setToken($tokenARaw);
		$tokenA->setSiteId(0);
		$tokenA->setCreatorId($userAId);
		$tokenA->setCreatedDate($now);
		$tokenA->setUser($userA);
		$tokenA->setExpiresAt($now->modify('+1 hour'));
		$em->persist($tokenA);

		$tokenBRaw = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$tokenB = new ApiToken();
		$tokenB->setToken($tokenBRaw);
		$tokenB->setSiteId(0);
		$tokenB->setCreatorId($userBId);
		$tokenB->setCreatedDate($now);
		$tokenB->setUser($userB);
		$tokenB->setExpiresAt($now->modify('+1 hour'));
		$em->persist($tokenB);
		$em->flush();

		$tokenAId = (int) $tokenA->getId();
		$tokenBId = (int) $tokenB->getId();

		$app = new Application();
		$app->setSiteId(0);
		$app->setCreatorId(0);
		$app->setCreatedDate($now);
		$app->setProperties(new ArrayCollection());
		$app->setProperty('name', 'notif-app-'.$suffix);
		$em->persist($app);
		$em->flush();
		$appId = (int) $app->getId();

		$siteDomain = 'notif-test-'.$suffix.'.example.test';
		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$site->setProperties(new ArrayCollection());
		$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $siteDomain);
		$site->setProperty('name', 'Notif Test Site');
		$site->setProperty('application', $appId);
		$em->persist($site);
		$em->flush();
		$siteId = (int) $site->getId();

		$client->setServerParameter('HTTP_HOST', $siteDomain);

		try {
			$ids = $dispatcher->dispatch(new NotificationMessage(
				category: 'pipeline.alert',
				title: 'Test alert '.$suffix,
				body: 'Body content '.$suffix,
				recipientUserIds: [$userAId],
				siteId: 0,
				severity: NotificationSeverity::Info,
				actionUrl: 'javascript:alert(1)', // Must be stripped fail-closed
				actorUserId: $userBId,
				dedupeKey: 'integ_'.$suffix,
			));
			self::assertCount(1, $ids);
			$notifId = $ids[0];

			// Duplicate dedupe key is suppressed cleanly.
			$dupeIds = $dispatcher->dispatch(new NotificationMessage(
				category: 'pipeline.alert',
				title: 'Duplicate',
				body: 'Duplicate body',
				recipientUserIds: [$userAId],
				siteId: 0,
				dedupeKey: 'integ_'.$suffix,
			));
			self::assertSame([], $dupeIds);

			// User A lists notifications; unsafe actionUrl was dropped.
			$client->request('GET', '/api/admin/notifications', server: ['HTTP_X_AUTH_TOKEN' => $tokenARaw]);
			self::assertResponseIsSuccessful();
			$listData = json_decode((string) $client->getResponse()->getContent(), true);
			self::assertSame(1, $listData['unreadCount']);
			self::assertNull($listData['items'][0]['actionUrl']);

			// Unread count returns ETag and honors If-None-Match -> 304.
			$client->request('GET', '/api/admin/notifications/unread-count', server: ['HTTP_X_AUTH_TOKEN' => $tokenARaw]);
			self::assertResponseIsSuccessful();
			$etag = $client->getResponse()->headers->get('ETag');
			self::assertNotEmpty($etag);

			$client->request('GET', '/api/admin/notifications/unread-count', server: ['HTTP_X_AUTH_TOKEN' => $tokenARaw, 'HTTP_IF_NONE_MATCH' => $etag]);
			self::assertSame(304, $client->getResponse()->getStatusCode());

			// Valid preference update succeeds; invalid hour fails closed with 400.
			$client->request('PUT', '/api/admin/notifications/preferences', server: ['HTTP_X_AUTH_TOKEN' => $tokenARaw, 'CONTENT_TYPE' => 'application/json'], content: json_encode([
				'siteId' => 0,
				'digestHourLocal' => 8,
				'digestDayOfWeek' => 2,
				'preferences' => [
					['category' => 'pipeline.alert', 'channel' => 'in_app', 'cadence' => 'instant'],
				],
			], JSON_THROW_ON_ERROR));
			self::assertResponseIsSuccessful();

			$client->request('PUT', '/api/admin/notifications/preferences', server: ['HTTP_X_AUTH_TOKEN' => $tokenARaw, 'CONTENT_TYPE' => 'application/json'], content: json_encode([
				'siteId' => 0,
				'digestHourLocal' => 99,
				'digestDayOfWeek' => 1,
				'preferences' => [],
			], JSON_THROW_ON_ERROR));
			self::assertSame(400, $client->getResponse()->getStatusCode());

			// Mark read updates unread count.
			$client->request('POST', '/api/admin/notifications/'.$notifId.'/read', server: ['HTTP_X_AUTH_TOKEN' => $tokenARaw]);
			self::assertResponseIsSuccessful();

			// Cross-user isolation: user B cannot read/mark user A's notification.
			$client->request('POST', '/api/admin/notifications/'.$notifId.'/unread', server: ['HTTP_X_AUTH_TOKEN' => $tokenBRaw]);
			self::assertSame(404, $client->getResponse()->getStatusCode());

			// DSAR export for user A includes notification + preference.
			$export = $dsar->exportSubjectData(
				new DataSubjectIdentifier(userId: $userAId, email: null, subjectId: null, siteId: 0),
				new DataSubjectExportContext(includeAttachments: false, maxRecordsPerCategory: 50, siteId: 0),
			);
			self::assertCount(1, $export->records['notifications'] ?? []);
			self::assertCount(1, $export->records['preferences'] ?? []);

			// DSAR erasure for actor (user B) nulls actor_user_id on user A's notification.
			$dsar->eraseSubjectData(
				new DataSubjectIdentifier(userId: $userBId, email: null, subjectId: null, siteId: 0),
				new DataSubjectErasureContext(strategy: ErasureStrategy::ANONYMIZE, allowLegalHoldOverride: false, siteId: 0, requestUuid: '00000000-0000-4000-8000-000000000002'),
			);
			$actorAfter = $conn->fetchOne(
				$tableNames->qualifySql('SELECT actor_user_id FROM notifications WHERE id = :id'),
				['id' => $notifId],
			);
			self::assertNull($actorAfter);

			// DSAR erasure for user A deletes notification & preferences.
			$dsar->eraseSubjectData(
				new DataSubjectIdentifier(userId: $userAId, email: null, subjectId: null, siteId: 0),
				new DataSubjectErasureContext(strategy: ErasureStrategy::DELETE, allowLegalHoldOverride: false, siteId: 0, requestUuid: '00000000-0000-4000-8000-000000000003'),
			);
			$remaining = (int) $conn->fetchOne(
				$tableNames->qualifySql('SELECT COUNT(*) FROM notifications WHERE recipient_user_id = :uid'),
				['uid' => $userAId],
			);
			self::assertSame(0, $remaining);
		} finally {
			$allIds = [$tokenAId, $tokenBId, $userAId, $userBId, $siteId, $appId];
			$conn->executeStatement(
				$tableNames->qualifySql('DELETE FROM audit_log_entries WHERE user_id IN (:ids) OR object_id IN (:ids)'),
				['ids' => $allIds],
				['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER],
			);
			$conn->executeStatement($tableNames->qualifySql('DELETE FROM notifications WHERE recipient_user_id IN (:a, :b)'), ['a' => $userAId, 'b' => $userBId]);
			$conn->executeStatement($tableNames->qualifySql('DELETE FROM user_notification_preferences WHERE user_id IN (:a, :b)'), ['a' => $userAId, 'b' => $userBId]);
			$conn->executeStatement($tableNames->qualifySql('DELETE FROM object_properties WHERE object_id IN (:ids)'), ['ids' => $allIds], ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]);
			$conn->executeStatement($tableNames->qualifySql('DELETE FROM object_lookup WHERE id IN (:ids)'), ['ids' => [$tokenAId, $tokenBId]], ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]);
			$conn->executeStatement($tableNames->qualifySql('DELETE FROM object_lookup WHERE id IN (:ids)'), ['ids' => [$userAId, $userBId, $siteId, $appId]], ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]);
		}
	}

	public function testPipelineContextLinkProvider(): void
	{
		$provider = new NotificationPipelineContextLinkProvider();
		self::assertTrue($provider->supports('notification'));
		self::assertTrue($provider->supports('notification_category'));
		self::assertFalse($provider->supports('order'));
		self::assertSame(['label' => 'Notification Center', 'path' => '/notifications'], $provider->resolveLink(1, 'notification', '42'));
		self::assertNull($provider->resolveLink(1, 'order', '42'));
	}
}
