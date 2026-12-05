<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Config;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Validated environment configuration for Purpose 1 (OTLP) and Purpose 2 (remote anonymous report).
 *
 * Uses plugin-owned TELEMETRY_* env variables so the OTel SDK never reads OTEL_* implicitly.
 */
final readonly class TelemetryConfig
{
	private const LOOPBACK_HOSTS = ['127.0.0.1', 'localhost', '::1', '[::1]'];

	public string $otlpEndpoint;
	public int $exportTimeoutMs;
	public int $queueSampleIntervalSeconds;
	public int $workerFlushIntervalSeconds;
	public ?string $remoteReportEndpoint;

	public function __construct(
		#[Autowire('%env(bool:default:telemetry_default_false:TELEMETRY_ENABLED)%')]
		public bool $enabled = false,
		#[Autowire('%env(default:telemetry_default_otlp_endpoint:TELEMETRY_OTLP_ENDPOINT)%')]
		string $otlpEndpoint = 'http://127.0.0.1:4318',
		#[Autowire('%env(default:telemetry_default_empty:TELEMETRY_OTLP_HEADERS)%')]
		private string $otlpHeadersRaw = '',
		#[Autowire('%env(int:default:telemetry_default_timeout_ms:TELEMETRY_EXPORT_TIMEOUT_MS)%')]
		int $exportTimeoutMs = 250,
		#[Autowire('%env(int:default:telemetry_default_queue_interval:TELEMETRY_QUEUE_SAMPLE_INTERVAL)%')]
		int $queueSampleIntervalSeconds = 30,
		#[Autowire('%env(int:default:telemetry_default_flush_interval:TELEMETRY_WORKER_FLUSH_INTERVAL)%')]
		int $workerFlushIntervalSeconds = 15,
		#[Autowire('%env(bool:default:telemetry_default_false:TELEMETRY_SITE_ATTRIBUTE)%')]
		public bool $siteAttributeEnabled = false,
		#[Autowire('%env(default:telemetry_default_empty:TELEMETRY_REMOTE_REPORT_ENDPOINT)%')]
		string $remoteReportEndpoint = '',
	) {
		$this->otlpEndpoint = $this->validateOtlpEndpoint($otlpEndpoint, '' !== trim($otlpHeadersRaw));
		$this->exportTimeoutMs = max(50, min(5000, $exportTimeoutMs));
		$this->queueSampleIntervalSeconds = max(5, min(3600, $queueSampleIntervalSeconds));
		$this->workerFlushIntervalSeconds = max(5, min(300, $workerFlushIntervalSeconds));
		$this->remoteReportEndpoint = $this->validateRemoteReportEndpoint($remoteReportEndpoint);
	}

	public function getOtlpMetricsEndpoint(): string
	{
		return rtrim($this->otlpEndpoint, '/').'/v1/metrics';
	}

	public function getRedactedOtlpEndpoint(): string
	{
		$parts = parse_url($this->otlpEndpoint);
		if (!is_array($parts)) {
			return '[invalid]';
		}

		$scheme = strtolower($parts['scheme'] ?? 'http');
		$host = $parts['host'] ?? '';
		$port = isset($parts['port']) ? ':'.$parts['port'] : '';

		return sprintf('%s://%s%s', $scheme, $host, $port);
	}

	/** @return array<string,string> */
	public function getOtlpHeaders(): array
	{
		if ('' === trim($this->otlpHeadersRaw)) {
			return [];
		}

		$headers = [];
		foreach (explode(',', $this->otlpHeadersRaw) as $pair) {
			$pair = trim($pair);
			if ('' === $pair || !str_contains($pair, '=')) {
				continue;
			}
			[$key, $value] = explode('=', $pair, 2);
			$key = trim($key);
			$value = trim($value);
			if ('' !== $key && '' !== $value) {
				$headers[$key] = $value;
			}
		}

		return $headers;
	}

	public function hasOtlpHeaders(): bool
	{
		return [] !== $this->getOtlpHeaders();
	}

	public function getValidatedRemoteReportEndpoint(): ?string
	{
		return $this->remoteReportEndpoint;
	}

	private function validateOtlpEndpoint(string $raw, bool $hasHeaders): string
	{
		$trimmed = trim($raw);
		$parts = parse_url($trimmed);
		$scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
		$host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';

		if (
			!is_array($parts) ||
			!in_array($scheme, ['http', 'https'], true) ||
			'' === $host ||
			isset($parts['user']) ||
			isset($parts['pass']) ||
			isset($parts['query']) ||
			isset($parts['fragment'])
		) {
			throw new \InvalidArgumentException('TELEMETRY_OTLP_ENDPOINT must be a valid http(s) URL without userinfo, query, or fragment.');
		}

		if ($hasHeaders && 'http' === $scheme && !in_array($host, self::LOOPBACK_HOSTS, true)) {
			throw new \InvalidArgumentException('TELEMETRY_OTLP_HEADERS cannot be sent over plain HTTP to a non-loopback host.');
		}

		return rtrim($trimmed, '/');
	}

	private function validateRemoteReportEndpoint(string $raw): ?string
	{
		$trimmed = trim($raw);
		if ('' === $trimmed) {
			return null;
		}

		$parts = parse_url($trimmed);
		$scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
		$host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';

		if (
			!is_array($parts) ||
			!in_array($scheme, ['http', 'https'], true) ||
			'' === $host ||
			isset($parts['user']) ||
			isset($parts['pass']) ||
			isset($parts['query']) ||
			isset($parts['fragment'])
		) {
			throw new \InvalidArgumentException('TELEMETRY_REMOTE_REPORT_ENDPOINT must be a valid HTTPS URL without userinfo, query, or fragment.');
		}

		if ('https' !== $scheme && !in_array($host, self::LOOPBACK_HOSTS, true)) {
			throw new \InvalidArgumentException('TELEMETRY_REMOTE_REPORT_ENDPOINT must use HTTPS for non-loopback hosts.');
		}

		return $trimmed;
	}
}
