<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Connectors;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Connectors\ConnectorRegistry;
use iikiti\CMS\Controller\Api\PublicConnectorWebhookController;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\CMS\Repository\ConnectorSyncEventRepository;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

final class PublicConnectorWebhookControllerTest extends TestCase
{
	public function testRejectsOversizedPayloadWith413(): void
	{
		$controller = $this->buildController();
		$oversized = str_repeat('a', PublicConnectorWebhookController::MAX_BODY_BYTES + 1);
		$request = Request::create('/api/connectors/webhooks/hubspot/1/1', 'POST', [], [], [], [], $oversized);

		$response = $controller->receive('hubspot', 1, 1, $request);
		self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $response->getStatusCode());
	}

	public function testReturns404ForUnknownConnector(): void
	{
		$controller = $this->buildController();
		$request = Request::create('/api/connectors/webhooks/unknown/1/1', 'POST', [], [], [], [], '{}');

		$response = $controller->receive('unknown', 1, 1, $request);
		self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
	}

	private function buildController(): PublicConnectorWebhookController
	{
		return new PublicConnectorWebhookController(
			new ConnectorRegistry([]),
			$this->createStub(ConnectorBindingRepository::class),
			$this->createStub(ConnectedAccountRepository::class),
			$this->createStub(SiteRepository::class),
			$this->createStub(ConnectorSyncEventRepository::class),
			(new \ReflectionClass(PluginActivationChecker::class))->newInstanceWithoutConstructor(),
			(new \ReflectionClass(SecretsApi::class))->newInstanceWithoutConstructor(),
			$this->createStub(MessageBusInterface::class),
			(new \ReflectionClass(AuditRecorder::class))->newInstanceWithoutConstructor(),
			new ArrayAdapter(),
		);
	}
}
