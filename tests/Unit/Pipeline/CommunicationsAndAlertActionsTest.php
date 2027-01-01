<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Pipeline;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Node\CoreActionNodeHandler;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Pipeline\CommunicationsPipelineProvider;
use iikiti\Extension\Communications\Pipeline\ResendEmailActionHandler;
use iikiti\Extension\Communications\Pipeline\SelectTransportActionHandler;
use iikiti\Extension\Communications\Repository\EmailTransportRepository;
use iikiti\Extension\Communications\Service\TransportRouter;
use iikiti\Extension\Communications\Transport\EmailTransportProviderRegistry;
use iikiti\Extension\WebPush\Pipeline\SendWebPushNotificationActionHandler;
use iikiti\Extension\WebPush\Pipeline\WebPushPipelineActionProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CommunicationsAndAlertActionsTest extends TestCase
{
	public function testCommunicationsPipelineSocketsUseCanonicalDirectionsAndTypes(): void
	{
		$resendHandler = (new \ReflectionClass(ResendEmailActionHandler::class))->newInstanceWithoutConstructor();
		$provider = new CommunicationsPipelineProvider($resendHandler, new SelectTransportActionHandler());

		foreach ($provider->getTriggers() as $trigger) {
			foreach ($trigger->outputSockets as $socket) {
				self::assertSame('output', $socket->direction, sprintf('Trigger %s socket %s direction', $trigger->key, $socket->name));
				self::assertStringStartsWith('core.', $socket->type, sprintf('Trigger %s socket %s type', $trigger->key, $socket->name));
			}
		}

		foreach ($provider->getActions() as $action) {
			foreach ($action->inputSockets as $socket) {
				self::assertSame('input', $socket->direction, sprintf('Action %s input %s direction', $action->key, $socket->name));
				self::assertStringStartsWith('core.', $socket->type, sprintf('Action %s input %s type', $action->key, $socket->name));
			}
			foreach ($action->outputSockets as $socket) {
				self::assertSame('output', $socket->direction, sprintf('Action %s output %s direction', $action->key, $socket->name));
				self::assertStringStartsWith('core.', $socket->type, sprintf('Action %s output %s type', $action->key, $socket->name));
			}
		}

		// Starter definitions use valid `rule` AST and `in` socket wiring.
		$defs = $provider->getDefinitions();
		self::assertCount(2, $defs);
		foreach ($defs as $def) {
			foreach ($def->graph->nodes as $node) {
				if ('core.condition.if' === $node->key) {
					self::assertArrayHasKey('rule', $node->config);
					self::assertArrayNotHasKey('expression', $node->config);
				}
			}
		}
	}

	public function testWebPushPipelineActionUsesCanonicalSocketTypes(): void
	{
		$handler = (new \ReflectionClass(SendWebPushNotificationActionHandler::class))->newInstanceWithoutConstructor();
		$provider = new WebPushPipelineActionProvider($handler);

		foreach ($provider->getActions() as $action) {
			foreach ([...$action->inputSockets, ...$action->outputSockets] as $socket) {
				self::assertStringStartsWith('core.', $socket->type, sprintf('WebPush socket %s type', $socket->name));
			}
		}
	}

	public function testSelectTransportActionValidatesAndDeduplicatesBackupChain(): void
	{
		$handler = new SelectTransportActionHandler();
		$result = $handler->execute(new PipelineNodeContext(
			siteId: 1,
			nodeId: 'n1',
			nodeKey: 'comm.select_transport',
			executionMode: PipelineExecutionMode::ASYNC,
			inputs: [
				'primary_transport_id' => 10,
				'backup_transport_ids' => [10, 20, 30, 20],
				'fallback_to_priority' => false,
			],
		));

		self::assertSame(10, $result->outputs['primary_transport_id']);
		self::assertSame([20, 30], $result->outputs['backup_transport_ids']);
		self::assertFalse($result->outputs['fallback_to_priority']);
	}

	public function testTransportRouterExcludesMultipleFailedTransportIds(): void
	{
		$t1 = $this->makeTransport(1, 10);
		$t2 = $this->makeTransport(2, 20);
		$t3 = $this->makeTransport(3, 30);

		$repo = self::createStub(EmailTransportRepository::class);
		$repo->method('findBy')->willReturnCallback(static fn (array $criteria): array => 1 === ($criteria['site'] ?? null) ? [$t1, $t2, $t3] : []);

		$smtpProvider = self::createStub(\iikiti\Extension\Communications\Transport\EmailTransportProviderInterface::class);
		$smtpProvider->method('getKey')->willReturn('smtp');
		$smtpProvider->method('getDescriptor')->willReturn(new \iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor(
			key: 'smtp',
			label: 'SMTP',
			description: 'SMTP test',
			pluginSlug: null,
			authType: 'password',
			supportsWebhooks: false,
		));

		$activation = (new \ReflectionClass(\iikiti\CMS\Plugin\PluginActivationChecker::class))->newInstanceWithoutConstructor();
		$em = self::createStub(\Doctrine\ORM\EntityManagerInterface::class);
		$registry = new EmailTransportProviderRegistry([$smtpProvider], $activation, $em);

		$router = new TransportRouter($repo, $registry);
		$next = $router->resolveNextCandidate(1, EmailCategory::Transactional, [1, 2]);

		self::assertNotNull($next);
		self::assertSame(3, (int) $next->getId());
		self::assertNull($router->resolveNextCandidate(1, EmailCategory::Transactional, [1, 2, 3]));
	}

	public function testHttpRequestActionRejectsCrlfHeaders(): void
	{
		$handler = new CoreActionNodeHandler(
			self::createStub(EmailSenderInterface::class),
			(new \ReflectionClass(AuditRecorder::class))->newInstanceWithoutConstructor(),
			self::createStub(ConsentGateInterface::class),
			self::createStub(HttpClientInterface::class),
			new RequestStack(),
		);

		$result = $handler->execute(new PipelineNodeContext(
			siteId: 1,
			nodeId: 'http_1',
			nodeKey: 'core.action.http_request',
			executionMode: PipelineExecutionMode::ASYNC,
			config: [
				'url' => 'https://example.com/webhook',
				'headers' => [
					'X-Custom' => "ok\r\nInjected: bad",
				],
			],
		));

		self::assertSame('throw_error', $result->status);
		self::assertSame('invalid_header', $result->errorCode);
	}

	private function makeTransport(int $id, int $priority): EmailTransport
	{
		$t = new EmailTransport();
		$t->setProvider('smtp')->setCategories([])->setPriority($priority)->setEnabled(true)->setConfig([]);
		$t->setSiteId(1);
		$ref = new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id');
		$ref->setValue($t, $id);

		return $t;
	}
}
