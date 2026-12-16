<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Response\Composition\ResponseFragmentFormat;
use iikiti\CMS\Security\Firewall\FirewallAction;
use iikiti\CMS\Security\Firewall\FirewallFinding;
use iikiti\CMS\Security\Firewall\FirewallSecurityEvent;
use iikiti\Extension\Telemetry\Batch\AnonymousReportPruneHandler;
use iikiti\Extension\Telemetry\Batch\AnonymousReportPruneTaskProvider;
use iikiti\Extension\Telemetry\Batch\AnonymousReportTaskProvider;
use iikiti\Extension\Telemetry\Command\TelemetryCheckCommand;
use iikiti\Extension\Telemetry\Command\TelemetryReportCommand;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Listener\MessengerMetricsListener;
use iikiti\Extension\Telemetry\Listener\RollupFlushListener;
use iikiti\Extension\Telemetry\Otel\ExporterFactory;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\Otel\MeterProviderFactory;
use iikiti\Extension\Telemetry\Report\AnonymousReportBuilder;
use iikiti\Extension\Telemetry\Report\AnonymousReportSender;
use iikiti\Extension\Telemetry\Repository\TelemetrySettingsRepository;
use iikiti\Extension\Telemetry\Rollup\RollupBuffer;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use iikiti\Extension\Telemetry\Sink\RollupRuntimeMetricsSink;
use iikiti\Extension\Telemetry\TelemetryGate;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\PushMetricExporterInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

final class TelemetryCoverageTest extends TestCase
{
	#[\Override]
	protected function setUp(): void
	{
		if (!class_exists(\OpenTelemetry\SDK\Metrics\MeterProvider::class)) {
			self::markTestSkipped('Optional plugin package open-telemetry/sdk is not installed.');
		}
		parent::setUp();
	}

	public function testExporterFactoryCreatesMetricExporter(): void
	{
		if (!class_exists(\OpenTelemetry\Contrib\Otlp\ContentTypes::class)) {
			self::markTestSkipped('Optional plugin package open-telemetry/exporter-otlp is not installed.');
		}
		$config = new TelemetryConfig(enabled: true, otlpHeadersRaw: 'X-Key=val');
		$exporter = new ExporterFactory($config)->create();

		self::assertInstanceOf(PushMetricExporterInterface::class, $exporter);
	}

	public function testConfigRejectsQueryOrFragmentOnRemoteReportEndpoint(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		new TelemetryConfig(remoteReportEndpoint: 'https://telemetry.iikiti.com/v1/report?token=leak');
	}

	public function testTelemetryGateApiRoleWithNullCheckerAndReset(): void
	{
		$config = new TelemetryConfig(enabled: true);
		$gate = new TelemetryGate($config, 'api', null);
		self::assertFalse($gate->isEnabled());
		$gate->reset();
		self::assertFalse($gate->isEnabled());
	}

	public function testRollupBufferBucketsActiveFlushAndErrorSwallowing(): void
	{
		$cache = new ArrayAdapter();
		$item = $cache->getItem('iikiti_telemetry.anon_report_enabled');
		$item->set(true);
		$cache->save($item);

		$manager = new TelemetrySettingsManager('api', self::createStub(TelemetrySettingsRepository::class), null, $cache);

		$connection = $this->createMock(Connection::class);
		$connection->expects(self::exactly(2))->
			method('executeStatement')->
			willReturnCallback(static function (string $sql, array $params): int {
				self::assertStringContainsString('ON CONFLICT (bucket_date, metric_key) DO UPDATE', $sql);
				self::assertSame('2026-12-05', $params['date']);

				return 1;
			});

		$buffer = new RollupBuffer('api', $manager, $connection, new MockClock('2026-12-05 12:00:00'));
		$buffer->increment('http_requests', 5.0);
		$buffer->increment('http_requests', 45.0);
		$buffer->increment('http_requests', 90.0);
		$buffer->increment('http_requests', 200.0);
		$buffer->increment('http_requests', 400.0);
		$buffer->increment('http_requests', 900.0);
		$buffer->increment('http_requests', 1500.0);
		$buffer->increment('fiber_task_failures', null, 3);

		$buffered = $buffer->getBuffered();
		self::assertSame(7, $buffered['http_requests']['total']);
		self::assertSame(1, $buffered['http_requests']['b10']);
		self::assertSame(1, $buffered['http_requests']['bgt1000']);
		self::assertSame(3, $buffered['fiber_task_failures']['total']);

		$buffer->flush();
		self::assertSame([], $buffer->getBuffered());

		// Swallows DB exceptions without throwing
		$failingConn = self::createStub(Connection::class);
		$failingConn->method('executeStatement')->willThrowException(new \RuntimeException('db down'));
		$resilientBuffer = new RollupBuffer('api', $manager, $failingConn, new MockClock('2026-12-05 12:00:00'));
		$resilientBuffer->increment('http_requests', 10.0);
		$resilientBuffer->flush();
		self::assertSame([], $resilientBuffer->getBuffered());
	}

	public function testRollupFlushListenerAndSinkLifecycle(): void
	{
		$cache = new ArrayAdapter();
		$item = $cache->getItem('iikiti_telemetry.anon_report_enabled');
		$item->set(true);
		$cache->save($item);

		$manager = new TelemetrySettingsManager('api', self::createStub(TelemetrySettingsRepository::class), null, $cache);
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::atLeastOnce())->method('executeStatement')->willReturn(1);

		$buffer = new RollupBuffer('api', $manager, $connection, new MockClock('2026-12-05 12:00:00'));
		$sink = new RollupRuntimeMetricsSink($buffer);
		$sink->recordAsyncRequest('GET', 'https://x', 200, 12.0, true);
		$sink->recordApiSubrequest('POST', 'https://api', 201, 20.0, false);
		$sink->recordFiberGroup(2, 1.0, 2.0, 2);
		$sink->recordComposition(ResponseFragmentFormat::Html, 1);
		$sink->recordCacheLookup('rendered_fragments', true);
		$sink->recordCacheLookup('database_query', false);

		$listener = new RollupFlushListener($buffer);
		$kernel = self::createStub(HttpKernelInterface::class);
		$req = Request::create('/');
		$listener->onRequest(new RequestEvent($kernel, $req, HttpKernelInterface::MAIN_REQUEST));
		$listener->onFirewall(new FirewallSecurityEvent([], FirewallAction::Report, ['method' => 'GET', 'path' => '/', 'siteId' => 1, 'clientIp' => '1.1.1.1']));
		$listener->onFirewall(new FirewallSecurityEvent([new FirewallFinding('r', 'm', FirewallAction::Deny)], FirewallAction::Deny, ['method' => 'GET', 'path' => '/', 'siteId' => 1, 'clientIp' => '1.1.1.1']));
		$listener->onKernelTerminate(new TerminateEvent($kernel, $req, new Response()));

		$env = new Envelope(new \stdClass());
		$listener->onWorkerHandled(new WorkerMessageHandledEvent($env, 'webhooks'));
		$listener->onWorkerFailed(new WorkerMessageFailedEvent($env, 'webhooks', new \RuntimeException('fail')));
		$listener->onConsoleTerminate(new ConsoleTerminateEvent(new Command('test'), new ArrayInput([]), new NullOutput(), 0));
		$listener->reset();

		self::assertSame([], $buffer->getBuffered());
	}

	public function testMessengerListenerAndPruneAndTaskProviders(): void
	{
		$exporter = new InMemoryExporter();
		$config = new TelemetryConfig(enabled: true);
		$factory = new MeterProviderFactory(new ExporterFactory($config), 'test', 'consumer');
		$factory->setOverrideExporter($exporter);
		$listener = new MessengerMetricsListener(new TelemetryGate($config, 'consumer'), new Instruments($factory));

		$env = new Envelope(new \stdClass());
		$listener->onReceived(new WorkerMessageReceivedEvent($env, 'webhooks'));
		$listener->onHandled(new WorkerMessageHandledEvent($env, 'webhooks'));
		$listener->onReceived(new WorkerMessageReceivedEvent($env, 'webhooks'));
		$listener->onFailed(new WorkerMessageFailedEvent($env, 'webhooks', new \RuntimeException('err')));
		$listener->reset();
		$factory->forceFlush();

		$names = array_map(static fn ($m): string => $m->name, $exporter->collect());
		self::assertContains('iikiti.messenger.messages', $names);
		self::assertContains('iikiti.messenger.handling.duration', $names);

		// Prune handler
		$conn = $this->createMock(Connection::class);
		$conn->expects(self::once())->
			method('executeStatement')->
			with(
				self::stringContains('DELETE FROM telemetry_daily_rollups WHERE bucket_date < :cutoff'),
				['cutoff' => '2026-11-21'],
			)->
			willReturn(5);
		$prune = new AnonymousReportPruneHandler($conn, new MockClock('2026-12-05 12:00:00'));
		self::assertSame(5, $prune->pruneRollups());

		// Task providers
		$reportMsgs = iterator_to_array(new AnonymousReportTaskProvider()->createMessages([], null));
		$pruneMsgs = iterator_to_array(new AnonymousReportPruneTaskProvider()->createMessages([], null));
		self::assertCount(1, $reportMsgs);
		self::assertCount(1, $pruneMsgs);
	}

	public function testCommandsAndSenderFailurePaths(): void
	{
		$config = new TelemetryConfig(enabled: true, otlpHeadersRaw: 'Authorization=Bearer top-secret');
		$factory = new MeterProviderFactory(new ExporterFactory($config), 'test', 'consumer');
		$factory->setOverrideExporter(new InMemoryExporter());

		$checkTester = new CommandTester(new TelemetryCheckCommand($config, new TelemetryGate($config, 'consumer'), $factory));
		self::assertSame(Command::SUCCESS, $checkTester->execute([]));
		self::assertStringNotContainsString('top-secret', $checkTester->getDisplay());

		$settings = new TelemetrySettings()->
			setInstallId('11111111-2222-4333-8444-555555555555')->
			setAnonymousReportEnabled(true)->
			setReportCadence(TelemetrySettings::CADENCE_WEEKLY);
		$repo = self::createStub(TelemetrySettingsRepository::class);
		$repo->method('findGlobal')->willReturn($settings);
		$manager = new TelemetrySettingsManager('api', $repo, self::createStub(EntityManagerInterface::class));
		$builder = new AnonymousReportBuilder($manager, new AttributeSanitizer());

		// 500 failure from remote server
		$failingSender = new AnonymousReportSender(
			new TelemetryConfig(remoteReportEndpoint: 'https://telemetry.iikiti.com/v1/report'),
			$manager,
			$builder,
			new MockHttpClient(static fn (): MockResponse => new MockResponse('err', ['http_code' => 500])),
		);
		$reportTester = new CommandTester(new TelemetryReportCommand($builder, $failingSender));
		self::assertSame(Command::SUCCESS, $reportTester->execute(['--dry-run' => true]));
		self::assertSame(Command::FAILURE, $reportTester->execute(['--send' => true]));

		// Transport exception
		$exSender = new AnonymousReportSender(
			new TelemetryConfig(remoteReportEndpoint: 'https://telemetry.iikiti.com/v1/report'),
			$manager,
			$builder,
			new MockHttpClient(static function (): never {
				throw new TransportException('timeout');
			}),
		);
		$res = $exSender->sendIfDue(ignoreCadence: true);
		self::assertSame(AnonymousReportSender::STATUS_FAILED, $res['status']);
	}
}
