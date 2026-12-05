<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Otel;

use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\MetricExporter;
use OpenTelemetry\SDK\Common\Export\Http\PsrTransport;
use OpenTelemetry\SDK\Metrics\Data\Temporality;
use OpenTelemetry\SDK\Metrics\MetricExporterInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Builds an isolated OTLP/HTTP MetricExporter with a dedicated HTTP client,
 * bounded timeout, no redirects, zero retries, and delta temporality.
 */
final readonly class ExporterFactory
{
	public function __construct(
		private TelemetryConfig $config,
		private LoggerInterface $logger = new NullLogger(),
	) {
	}

	public function create(): MetricExporterInterface
	{
		$timeoutSeconds = $this->config->exportTimeoutMs / 1000.0;
		$httpClient = HttpClient::create([
			'timeout' => $timeoutSeconds,
			'max_duration' => $timeoutSeconds,
			'max_redirects' => 0,
		]);
		$psr18 = new Psr18Client($httpClient);

		$transport = new PsrTransport(
			client: $psr18,
			requestFactory: $psr18,
			streamFactory: $psr18,
			endpoint: $this->config->getOtlpMetricsEndpoint(),
			contentType: ContentTypes::PROTOBUF,
			headers: $this->config->getOtlpHeaders(),
			compression: [],
			retryDelay: 0,
			maxRetries: 0,
			logger: $this->logger,
			timeout: $timeoutSeconds,
		);

		return new MetricExporter($transport, Temporality::DELTA, $this->logger);
	}
}
