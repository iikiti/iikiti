<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use iikiti\CMS\Security\Firewall\FirewallAction;
use iikiti\CMS\Security\Firewall\FirewallBlockReason;
use iikiti\CMS\Security\Firewall\FirewallFinding;
use iikiti\CMS\Security\Firewall\FirewallSecurityEvent;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Listener\FirewallMetricsListener;
use iikiti\Extension\Telemetry\Listener\HttpServerMetricsListener;
use iikiti\Extension\Telemetry\Listener\TelemetryFlushListener;
use iikiti\Extension\Telemetry\Otel\ExporterFactory;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\Otel\MeterProviderFactory;
use iikiti\Extension\Telemetry\Queue\QueueDepthSampler;
use iikiti\Extension\Telemetry\TelemetryGate;
use OpenTelemetry\SDK\Metrics\Data\Metric;
use OpenTelemetry\SDK\Metrics\Data\Sum;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\PushMetricExporterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

final class TelemetryListenersAndSamplerTest extends TestCase
{
	#[\Override]
	protected function setUp(): void
	{
		if (!class_exists(\OpenTelemetry\SDK\Metrics\MeterProvider::class)) {
			self::markTestSkipped("Optional plugin package open-telemetry/sdk is not installed.");
		}
		parent::setUp();
	}

	public function testFirewallAndHttpListenersRecordBoundedMetrics(): void
	{
		$exporter = new InMemoryExporter();
		$config = new TelemetryConfig(enabled: true);
		$factory = new MeterProviderFactory(new ExporterFactory($config), 'test', 'consumer');
		$factory->setOverrideExporter($exporter);
		$gate = new TelemetryGate($config, 'consumer');
		$instruments = new Instruments($factory);

		$firewall = new FirewallMetricsListener($gate, $instruments, $config);
		$firewall->onFirewallSecurityEvent(new FirewallSecurityEvent([], FirewallAction::Report, ['method' => 'GET', 'path' => '/', 'siteId' => 1, 'clientIp' => '1.2.3.4']));
		$firewall->onFirewallSecurityEvent(new FirewallSecurityEvent([new FirewallFinding('r1', 'msg', FirewallAction::Report)], FirewallAction::Report, ['method' => 'GET', 'path' => '/', 'siteId' => 1, 'clientIp' => '1.2.3.4']));
		$firewall->onFirewallSecurityEvent(new FirewallSecurityEvent([new FirewallFinding('r2', 'msg', FirewallAction::Deny)], FirewallAction::Deny, ['method' => 'POST', 'path' => '/', 'siteId' => 1, 'clientIp' => '1.2.3.4'], [], FirewallBlockReason::RateLimit));

		$http = new HttpServerMetricsListener($gate, $instruments, $config);
		$kernel = self::createStub(HttpKernelInterface::class);
		$request = Request::create('/test');
		$request->attributes->set('_route', 'app_test');
		$http->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
		$http->onTerminate(new TerminateEvent($kernel, $request, new Response('', 200)));

		$factory->forceFlush();

		$metrics = [];
		foreach ($exporter->collect() as $metric) {
			$metrics[$metric->name] = $metric;
		}

		self::assertArrayHasKey('http.server.request.duration', $metrics);
		self::assertArrayHasKey('iikiti.firewall.evaluations', $metrics);

		$fwData = $metrics['iikiti.firewall.evaluations']->data;
		self::assertInstanceOf(Sum::class, $fwData);
		self::assertCount(3, $fwData->dataPoints);
	}

	public function testQueueDepthSamplerSkipsConsumerAndThrottlesWithClock(): void
	{
		$exporter = new InMemoryExporter();
		$config = new TelemetryConfig(enabled: true, queueSampleIntervalSeconds: 30);
		$factory = new MeterProviderFactory(new ExporterFactory($config), 'test', 'api');
		$factory->setOverrideExporter($exporter);
		$instruments = new Instruments($factory);

		$countAware = new class implements MessageCountAwareInterface {
			public function getMessageCount(): int
			{
				return 7;
			}
		};
		$receivers = new class($countAware) implements ServiceProviderInterface {
			public function __construct(private readonly object $countAware)
			{
			}

			public function get(string $id): mixed
			{
				return 'webhooks' === $id ? $this->countAware : new \stdClass();
			}

			public function has(string $id): bool
			{
				return in_array($id, ['webhooks', 'other'], true);
			}

			public function getProvidedServices(): array
			{
				return ['webhooks' => MessageCountAwareInterface::class, 'other' => \stdClass::class];
			}
		};

		// Consumer must skip completely
		$consumerSampler = new QueueDepthSampler(
			new TelemetryGate($config, 'consumer'),
			$config,
			$instruments,
			'consumer',
			$receivers,
			new ArrayAdapter(),
		);
		$consumerSampler->sampleIfDue();
		$factory->forceFlush();
		$consumerMetrics = $exporter->collect();
		self::assertCount(0, $consumerMetrics);

		// API samples once per 30s interval
		$clock = new MockClock('2026-12-05 12:00:00');
		$apiSampler = new QueueDepthSampler(
			new TelemetryGate($config, 'consumer'),
			$config,
			$instruments,
			'api',
			$receivers,
			new ArrayAdapter(),
			null,
			$clock,
		);
		$apiSampler->sampleIfDue();
		$clock->sleep(10);
		$apiSampler->sampleIfDue();
		$clock->sleep(25);
		$apiSampler->sampleIfDue();

		$factory->forceFlush();
		$collected = array_values(array_filter(
			$exporter->collect(),
			static fn (Metric $m): bool => 'messaging.queue.depth' === $m->name,
		));
		self::assertCount(1, $collected);
	}

	public function testFlushListenerSwallowsExportErrorsAndRateLimitsLogs(): void
	{
		$config = new TelemetryConfig(enabled: true);
		$failingExporter = new class implements PushMetricExporterInterface {
			public function export(iterable $batch): bool
			{
				throw new \RuntimeException('collector unreachable');
			}

			public function shutdown(): bool
			{
				return true;
			}

			public function forceFlush(): bool
			{
				return false;
			}
		};

		$factory = new MeterProviderFactory(new ExporterFactory($config), 'test', 'consumer');
		$factory->setOverrideExporter($failingExporter);
		// Trigger provider & instrument creation
		$factory->getProvider()->getMeter('test')->createCounter('c')->add(1);

		$logger = new class extends AbstractLogger {
			/** @var list<string> */
			public array $warnings = [];

			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->warnings[] = (string) $message;
			}
		};

		$listener = new TelemetryFlushListener(new TelemetryGate($config, 'consumer'), $factory, $config, $logger);
		$listener->flush();
		$listener->flush();

		self::assertCount(1, $logger->warnings);
	}
}
