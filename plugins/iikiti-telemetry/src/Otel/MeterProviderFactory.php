<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Otel;

use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Metrics\Exemplar\ExemplarFilter\NoneExemplarFilter;
use OpenTelemetry\SDK\Metrics\MeterProviderBuilder;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Metrics\MetricExporterInterface;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SemConv\ResourceAttributes;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Lazily constructs and caches the process-scoped OTel MeterProvider.
 *
 * Does NOT implement ResetInterface so long-lived workers reuse one provider
 * and monotonic per-worker stream identity ("{hostname}:{pid}").
 */
final class MeterProviderFactory
{
	private ?MeterProviderInterface $provider = null;
	private ?MetricExporterInterface $overrideExporter = null;

	public function __construct(
		private readonly ExporterFactory $exporterFactory,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'api',
	) {
	}

	/** @internal For testing with InMemoryExporter */
	public function setOverrideExporter(?MetricExporterInterface $exporter): void
	{
		$this->overrideExporter = $exporter;
		$this->provider = null;
	}

	public function getProvider(): MeterProviderInterface
	{
		if (null !== $this->provider) {
			return $this->provider;
		}

		$hostname = gethostname();
		$pid = getmypid();
		$instanceId = sprintf('%s:%s', false !== $hostname ? $hostname : 'unknown', false !== $pid ? (string) $pid : '0');

		$resource = ResourceInfo::create(Attributes::create([
			ResourceAttributes::SERVICE_NAME => 'iikiti',
			ResourceAttributes::SERVICE_INSTANCE_ID => $instanceId,
			ResourceAttributes::DEPLOYMENT_ENVIRONMENT_NAME => $this->environment,
			'iikiti.application_role' => $this->applicationRole,
		]));

		$exporter = $this->overrideExporter ?? $this->exporterFactory->create();
		$reader = new ExportingReader($exporter);

		return $this->provider = (new MeterProviderBuilder())->
			setResource($resource)->
			setExemplarFilter(new NoneExemplarFilter())->
			addReader($reader)->
			build();
	}

	public function forceFlush(): bool
	{
		if (null === $this->provider) {
			return true;
		}

		if ($this->provider instanceof \OpenTelemetry\SDK\Metrics\MeterProvider) {
			return $this->provider->forceFlush();
		}

		return true;
	}
}
