<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Webhook;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\CMS\Secrets\SiteMasterKeyManager;
use iikiti\Extension\Webhooks\MessageHandler\DeliverWebhookHandler;
use iikiti\Extension\Webhooks\Repository\WebhookDeliveryRepository;
use iikiti\Extension\Webhooks\Repository\WebhookSubscriptionRepository;
use iikiti\Extension\Webhooks\Service\WebhookHttpDeliverer;
use iikiti\Extension\Webhooks\Service\WebhookSecretStore;
use iikiti\Extension\Webhooks\Service\WebhookSigner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Messenger\MessageBusInterface;

final class DeliverWebhookHandlerTest extends TestCase
{
	public function testExponentialBackoffRespectsCapAndRetryAfter(): void
	{
		$connection = self::createStub(Connection::class);
		$em = self::createStub(EntityManagerInterface::class);
		$secretStore = new WebhookSecretStore(
			new SecretsApi(new SiteMasterKeyManager($em, new SecretsKeyring([], ''))),
			$em,
		);
		$handler = new DeliverWebhookHandler(
			connection: $connection,
			entityManager: $em,
			tableNames: new DatabaseTableNameResolver($connection),
			subscriptions: self::createStub(WebhookSubscriptionRepository::class),
			secretStore: $secretStore,
			signer: new WebhookSigner(),
			httpDeliverer: new WebhookHttpDeliverer(new MockHttpClient(), allowPrivateNetwork: true),
			messageBus: self::createStub(MessageBusInterface::class),
		);

		$attempt1 = $handler->computeBackoffSeconds(1);
		self::assertGreaterThanOrEqual(25, $attempt1);
		self::assertLessThanOrEqual(35, $attempt1);

		$attempt10 = $handler->computeBackoffSeconds(10);
		self::assertLessThanOrEqual(DeliverWebhookHandler::MAX_BACKOFF_SECONDS, $attempt10);

		$withRetryAfter = $handler->computeBackoffSeconds(1, 120);
		self::assertSame(120, $withRetryAfter);

		$cappedRetryAfter = $handler->computeBackoffSeconds(1, 99999);
		self::assertSame(DeliverWebhookHandler::MAX_BACKOFF_SECONDS, $cappedRetryAfter);
	}
}
