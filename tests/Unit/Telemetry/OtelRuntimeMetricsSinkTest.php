<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use iikiti\CMS\Response\Composition\ResponseFragmentFormat;
use iikiti\CMS\Telemetry\PluginMetricDefinition;
use iikiti\CMS\Telemetry\PluginMetricProviderInterface;
use iikiti\CMS\Telemetry\PluginMetricType;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Otel\ExporterFactory;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\Otel\MeterProviderFactory;
use iikiti\Extension\Telemetry\Routing\ApiRouteNameResolver;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use iikiti\Extension\Telemetry\Sink\OtelRuntimeMetricsSink;
use iikiti\Extension\Telemetry\TelemetryGate;
use OpenTelemetry\SDK\Metrics\Data\Metric;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;

final class OtelRuntimeMetricsSinkTest extends TestCase
{
	#[\Override]
	protected function setUp(): void
	{
		if (!class_exists(\OpenTelemetry\SDK\Metrics\MeterProvider::class)) {
			self::markTestSkipped('Optional plugin package open-telemetry/sdk is not installed.');
		}
		parent::setUp();
	}

	public function testConsumerGateNeverTouchesDatabaseOrActivationChecker(): void
	{
		$gate = new TelemetryGate(
			new TelemetryConfig(enabled: true),
			'consumer',
			null,
		);

		self::assertTrue($gate->isEnabled());

		$gateDisabled = new TelemetryGate(
			new TelemetryConfig(enabled: false),
			'consumer',
			null,
		);
		self::assertFalse($gateDisabled->isEnabled());
	}

	public function testApiRouteNameResolverUsesClonedContextAndFallsBackToOther(): void
	{
		$matcher = new class implements UrlMatcherInterface {
			private RequestContext $context;

			public function __construct()
			{
				$this->context = new RequestContext('', 'GET');
			}

			public function setContext(RequestContext $context): void
			{
				$this->context = $context;
			}

			public function getContext(): RequestContext
			{
				return $this->context;
			}

			/** @return array<string,mixed> */
			public function match(string $pathinfo): array
			{
				if ('/api/public/pages' === $pathinfo && 'POST' === $this->context->getMethod()) {
					return ['_route' => 'api_public_pages_create'];
				}
				if ('/api/public/pages' === $pathinfo) {
					throw new MethodNotAllowedException(['POST']);
				}

				throw new ResourceNotFoundException();
			}
		};

		$resolver = new ApiRouteNameResolver($matcher);

		self::assertSame('api_public_pages_create', $resolver->resolve('POST', 'https://api.local/api/public/pages?token=secret'));
		self::assertSame('GET', $matcher->getContext()->getMethod());
		self::assertSame('other', $resolver->resolve('GET', 'https://api.local/unknown/path'));
	}

	public function testExportsCoreAndSanitizedPluginMetricsToInMemoryExporter(): void
	{
		$exporter = new InMemoryExporter();
		$config = new TelemetryConfig(enabled: true);
		$providerFactory = new MeterProviderFactory(new ExporterFactory($config), 'test', 'consumer');
		$providerFactory->setOverrideExporter($exporter);

		$pluginProvider = new class implements PluginMetricProviderInterface {
			public function getMetricDefinitions(): array
			{
				return [
					new PluginMetricDefinition(
						pluginSlug: 'iikiti-webhooks',
						name: 'deliveries',
						type: PluginMetricType::Counter,
						unit: '{delivery}',
						description: 'Webhook deliveries',
						allowedAttributes: ['outcome'],
					),
				];
			}
		};

		$gate = new TelemetryGate($config, 'consumer');
		$instruments = new Instruments($providerFactory, [$pluginProvider]);
		$sink = new OtelRuntimeMetricsSink($gate, $instruments, new AttributeSanitizer(), null, 'https://api.internal.local');

		$sink->recordAsyncRequest('GET', 'https://api.internal.local/v1/pages?token=abc', 200, 15.0, false);
		$sink->recordAsyncRequest('GET', 'https://external.example.com/oembed', 502, 120.0, true);
		$sink->recordFiberGroup(16, 2.0, 10.0, 1, 32);
		$sink->recordComposition(ResponseFragmentFormat::Html, 4);
		$sink->recordCacheLookup('database_query', true);
		$sink->recordPluginCounter('iikiti-webhooks', 'deliveries', 2, [
			'outcome' => 'ok',
			'secret_ip' => '192.168.0.1',
		]);

		$providerFactory->forceFlush();

		$names = array_map(static fn (Metric $m): string => $m->name, $exporter->collect());
		self::assertContains('iikiti.fiber.http.request.duration', $names);
		self::assertContains('iikiti.fiber.group.saturation', $names);
		self::assertContains('iikiti.fiber.task.failures', $names);
		self::assertContains('iikiti.response.compositions', $names);
		self::assertContains('iikiti.cache.lookups', $names);
		self::assertContains('iikiti.plugin.iikiti-webhooks.deliveries', $names);
	}
}
