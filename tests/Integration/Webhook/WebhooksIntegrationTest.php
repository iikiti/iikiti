<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Webhook;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\Webhooks\Batch\WebhookDeliveryPruneBatchHandler;
use iikiti\Extension\Webhooks\Command\WebhooksPruneCommand;
use iikiti\Extension\Webhooks\Entity\WebhookDelivery;
use iikiti\Extension\Webhooks\Message\DeliverWebhook;
use iikiti\Extension\Webhooks\MessageHandler\DeliverWebhookHandler;
use iikiti\Extension\Webhooks\Repository\WebhookDeliveryAttemptRepository;
use iikiti\Extension\Webhooks\Repository\WebhookDeliveryRepository;
use iikiti\Extension\Webhooks\Repository\WebhookSubscriptionRepository;
use iikiti\Extension\Webhooks\Service\WebhookHttpDeliverer;
use iikiti\Extension\Webhooks\Service\WebhookReplayService;
use iikiti\Extension\Webhooks\Service\WebhookSecretStore;
use iikiti\Extension\Webhooks\Service\WebhookSigner;
use iikiti\Extension\Webhooks\Service\WebhookSubscriptionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class WebhooksIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	private Connection $conn;
	private DatabaseTableNameResolver $tableNames;
	private ?int $createdSiteId = null;
	private mixed $prevKeyring = null;
	private mixed $prevActiveKeyId = null;

	#[\Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->prevKeyring = $_ENV['SECRETS_KEYRING'] ?? null;
		$this->prevActiveKeyId = $_ENV['SECRETS_ACTIVE_KEY_ID'] ?? null;
		$key = base64_encode(str_repeat('k', 32));
		$_ENV['SECRETS_KEYRING'] = $_SERVER['SECRETS_KEYRING'] = json_encode(['test-k1' => $key], JSON_THROW_ON_ERROR);
		$_ENV['SECRETS_ACTIVE_KEY_ID'] = $_SERVER['SECRETS_ACTIVE_KEY_ID'] = 'test-k1';
		self::bootKernel();
		/** @var EntityManagerInterface $em */
		$em = self::getContainer()->get(EntityManagerInterface::class);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = self::getContainer()->get(DatabaseTableNameResolver::class);
		$this->em = $em;
		$this->conn = $em->getConnection();
		$this->tableNames = $tableNames;
	}

	#[\Override]
	protected function tearDown(): void
	{
		if (null !== $this->createdSiteId) {
			$this->conn->executeStatement(
				sprintf('DELETE FROM %s WHERE site_id = :siteId', $this->tableNames->resolve('webhook_subscriptions')),
				['siteId' => $this->createdSiteId],
			);
			$this->createdSiteId = null;
		}
		if (null === $this->prevKeyring) {
			unset($_ENV['SECRETS_KEYRING'], $_SERVER['SECRETS_KEYRING']);
		} else {
			$_ENV['SECRETS_KEYRING'] = $_SERVER['SECRETS_KEYRING'] = $this->prevKeyring;
		}
		if (null === $this->prevActiveKeyId) {
			unset($_ENV['SECRETS_ACTIVE_KEY_ID'], $_SERVER['SECRETS_ACTIVE_KEY_ID']);
		} else {
			$_ENV['SECRETS_ACTIVE_KEY_ID'] = $_SERVER['SECRETS_ACTIVE_KEY_ID'] = $this->prevActiveKeyId;
		}
		parent::tearDown();
	}

	public function testSubscriptionLifecycleSecretRotationDeliveryReplayAndPruning(): void
	{
		$site = $this->createTestSite();
		$siteId = (int) $site->getId();

		/** @var WebhookSubscriptionManager $manager */
		$manager = self::getContainer()->get(WebhookSubscriptionManager::class);
		/** @var SecretsApi $secretsApi */
		$secretsApi = self::getContainer()->get(SecretsApi::class);
		/** @var EventDispatcherInterface $dispatcher */
		$dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
		/** @var WebhookDeliveryRepository $deliveryRepo */
		$deliveryRepo = self::getContainer()->get(WebhookDeliveryRepository::class);
		/** @var WebhookDeliveryAttemptRepository $attemptRepo */
		$attemptRepo = self::getContainer()->get(WebhookDeliveryAttemptRepository::class);
		/** @var WebhookSubscriptionRepository $subRepo */
		$subRepo = self::getContainer()->get(WebhookSubscriptionRepository::class);
		/** @var WebhookSecretStore $secretStore */
		$secretStore = self::getContainer()->get(WebhookSecretStore::class);
		/** @var WebhookSigner $signer */
		$signer = self::getContainer()->get(WebhookSigner::class);
		/** @var MessageBusInterface $bus */
		$bus = self::getContainer()->get(MessageBusInterface::class);
		/** @var WebhookReplayService $replayService */
		$replayService = self::getContainer()->get(WebhookReplayService::class);
		/** @var WebhookDeliveryPruneBatchHandler $pruner */
		$pruner = self::getContainer()->get(WebhookDeliveryPruneBatchHandler::class);

		// 1. Create subscription & verify encrypted secret in SecretsApi
		$created = $manager->create($site, [
			'name' => 'Static Rebuild Hook',
			'targetUrl' => 'https://93.184.216.34/webhook',
			'eventTypes' => ['content.*'],
			'maxRetries' => 3,
			'timeoutSeconds' => 5,
		]);
		$sub = $created['subscription'];
		$subId = (int) $sub->getId();
		$initialSecret = $created['signingSecret'];

		self::assertStringStartsWith('whsec_', $initialSecret);
		self::assertTrue($secretsApi->has($site, WebhookSecretStore::currentKey($subId)));
		self::assertSame($initialSecret, $manager->revealSecret($site, $subId));

		// 2. Rotate secret & verify dual-secret active list
		$rotated = $manager->rotateSecret($site, $subId, 24);
		self::assertNotSame($initialSecret, $rotated['signingSecret']);
		self::assertCount(2, $secretStore->getActiveSecretsForSigning($site, $sub));

		// 3. Dispatch ContentPublishingEvent -> enqueues WebhookDelivery via DBAL
		$dispatcher->dispatch(
			new ContentPublishingEvent(
				objectType: 'page',
				objectId: 999,
				siteId: $siteId,
				lifecycleState: 'published',
				slug: 'launch',
				title: 'Launch Page',
				revisionNumber: 1,
			),
			ContentPublishingEvents::PUBLISHED,
		);

		$found = $deliveryRepo->search($siteId, ['subscriptionId' => $subId]);
		self::assertSame(1, $found['total']);
		$delivery = $found['items'][0];
		$deliveryId = (int) $delivery->getId();
		self::assertSame(WebhookDelivery::STATUS_PENDING, $delivery->getStatus());
		self::assertSame('content.published', $delivery->getEventType());

		// 4. Deliver against MockHttpClient returning 200 and verify Standard Webhooks signature
		$capturedHeaders = [];
		$capturedBody = '';
		$mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedHeaders, &$capturedBody): MockResponse {
			$capturedHeaders = $options['normalized_headers'] ?? [];
			$capturedBody = is_string($options['body'] ?? null) ? $options['body'] : '';

			return new MockResponse('{"received":true}', ['http_code' => 200, 'response_headers' => ['content-type: application/json']]);
		});

		$handler = new DeliverWebhookHandler(
			connection: $this->conn,
			entityManager: $this->em,
			tableNames: $this->tableNames,
			subscriptions: $subRepo,
			secretStore: $secretStore,
			signer: $signer,
			httpDeliverer: new WebhookHttpDeliverer($mockClient, allowPrivateNetwork: true),
			messageBus: $bus,
		);
		$handler(new DeliverWebhook($deliveryId));

		$this->em->clear();
		$refreshedDelivery = $deliveryRepo->find($deliveryId);
		self::assertInstanceOf(WebhookDelivery::class, $refreshedDelivery);
		self::assertSame(WebhookDelivery::STATUS_SUCCEEDED, $refreshedDelivery->getStatus());
		self::assertSame(200, $refreshedDelivery->getLastHttpStatus());
		self::assertCount(1, $attemptRepo->findByDelivery($deliveryId));

		$sigHeader = trim(substr((string) ($capturedHeaders['webhook-signature'][0] ?? ''), strlen('webhook-signature:')));
		$tsHeader = trim(substr((string) ($capturedHeaders['webhook-timestamp'][0] ?? ''), strlen('webhook-timestamp:')));
		$idHeader = trim(substr((string) ($capturedHeaders['webhook-id'][0] ?? ''), strlen('webhook-id:')));
		self::assertTrue($signer->verify($capturedBody, $idHeader, $tsHeader, $sigHeader, $rotated['signingSecret']));
		self::assertTrue($signer->verify($capturedBody, $idHeader, $tsHeader, $sigHeader, $initialSecret));

		// 5. Replay delivery & verify fresh delivery_uuid + link
		$replayedId = $replayService->replay($siteId, $deliveryId);
		$replayed = $deliveryRepo->find($replayedId);
		self::assertInstanceOf(WebhookDelivery::class, $replayed);
		self::assertSame($deliveryId, $replayed->getReplayedFromDeliveryId());
		self::assertNotSame($refreshedDelivery->getDeliveryUuid(), $replayed->getDeliveryUuid());

		// 6. Prune only terminal deliveries & verify CLI rejects invalid --site
		$this->conn->executeStatement(
			sprintf('UPDATE %s SET created_at = date_trunc(\'second\', NOW()) - INTERVAL \'40 days\' WHERE site_id = :siteId', $this->tableNames->resolve('webhook_deliveries')),
			['siteId' => $siteId],
		);
		// Only the succeeded delivery should be pruned; the pending replayed one must remain.
		self::assertSame(1, $pruner->pruneDeliveries(30, $siteId));

		$pruneCmd = new WebhooksPruneCommand($pruner);
		$tester = new CommandTester($pruneCmd);
		self::assertSame(Command::INVALID, $tester->execute(['--site' => 'abc']));

		// 7. Regression for P0: multi-attempt 5xx retry WITHOUT clearing EntityManager reaches dead_letter
		$failHandler = new DeliverWebhookHandler(
			connection: $this->conn,
			entityManager: $this->em,
			tableNames: $this->tableNames,
			subscriptions: $subRepo,
			secretStore: $secretStore,
			signer: $signer,
			httpDeliverer: new WebhookHttpDeliverer(new MockHttpClient([
				new MockResponse('err1', ['http_code' => 502]),
				new MockResponse('err2', ['http_code' => 502]),
				new MockResponse('err3', ['http_code' => 502]),
				new MockResponse('err4', ['http_code' => 502]),
			]), allowPrivateNetwork: true),
			messageBus: $bus,
		);
		// maxRetries = 3 => maxAttempts = 4; call 4 times without clearing EM
		for ($i = 0; $i < 4; ++$i) {
			$failHandler(new DeliverWebhook($replayedId));
		}
		$this->em->clear();
		$dead = $deliveryRepo->find($replayedId);
		self::assertInstanceOf(WebhookDelivery::class, $dead);
		self::assertSame(WebhookDelivery::STATUS_DEAD_LETTER, $dead->getStatus());
		self::assertSame(4, $dead->getAttemptCount());

		$site = $this->em->find(Site::class, $siteId);
		self::assertInstanceOf(Site::class, $site);
		$manager->delete($site, $subId);
		self::assertFalse($secretsApi->has($site, WebhookSecretStore::currentKey($subId)));
		self::assertFalse($secretsApi->has($site, WebhookSecretStore::previousKey($subId)));
	}

	private function createTestSite(): Site
	{
		$site = $this->em->getRepository(Site::class)->findOneBy([]);
		self::assertInstanceOf(Site::class, $site);
		$this->createdSiteId = (int) $site->getId();

		return $site;
	}
}
