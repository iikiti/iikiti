<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Report;

use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends the opt-in anonymous telemetry report via a dedicated, hardened HTTP client.
 */
final readonly class AnonymousReportSender
{
	public const string STATUS_SENT = 'sent';
	public const string STATUS_DISABLED = 'disabled';
	public const string STATUS_NOT_DUE = 'not_due';
	public const string STATUS_SKIPPED_NO_ENDPOINT = 'skipped_no_endpoint';
	public const string STATUS_FAILED = 'failed';

	private HttpClientInterface $httpClient;

	public function __construct(
		private TelemetryConfig $config,
		private TelemetrySettingsManager $settingsManager,
		private AnonymousReportBuilder $builder,
		#[Autowire(expression: 'null')]
		?HttpClientInterface $httpClient = null,
		private LoggerInterface $logger = new NullLogger(),
		private ClockInterface $clock = new NativeClock(),
	) {
		$this->httpClient = $httpClient ?? HttpClient::create([
			'timeout' => 5.0,
			'max_duration' => 5.0,
			'max_redirects' => 0,
		]);
	}

	/** @return array{status:string,payload?:array<string,mixed>,error?:string} */
	public function sendIfDue(bool $ignoreCadence = false): array
	{
		$settings = $this->settingsManager->getOrInitializeSettings();
		if (!$settings->isAnonymousReportEnabled()) {
			return ['status' => self::STATUS_DISABLED];
		}

		$now = $this->clock->now();
		if (!$ignoreCadence && !$this->isDue($settings, $now)) {
			return ['status' => self::STATUS_NOT_DUE];
		}

		$endpoint = $this->config->getValidatedRemoteReportEndpoint();
		if (null === $endpoint) {
			$this->logger->info('Anonymous telemetry report skipped because TELEMETRY_REMOTE_REPORT_ENDPOINT is not configured.');

			return ['status' => self::STATUS_SKIPPED_NO_ENDPOINT];
		}

		$payload = $this->builder->build($settings);

		try {
			$response = $this->httpClient->request('POST', $endpoint, [
				'json' => $payload,
				'timeout' => 5.0,
				'max_duration' => 5.0,
				'max_redirects' => 0,
				'headers' => [
					'Content-Type' => 'application/json',
					'User-Agent' => 'iikiti-telemetry/1.0',
				],
			]);
			$statusCode = $response->getStatusCode();
			$succeeded = $statusCode >= 200 && $statusCode < 300;
			$this->settingsManager->recordAttempt($now, $succeeded);

			if (!$succeeded) {
				$this->logger->warning('Anonymous telemetry report returned HTTP {status}.', ['status' => $statusCode]);

				return ['status' => self::STATUS_FAILED, 'error' => 'HTTP '.$statusCode];
			}

			return ['status' => self::STATUS_SENT, 'payload' => $payload];
		} catch (\Throwable $exception) {
			$this->settingsManager->recordAttempt($now, false);
			$this->logger->warning('Anonymous telemetry report failed: '.$exception->getMessage());

			return ['status' => self::STATUS_FAILED, 'error' => $exception->getMessage()];
		}
	}

	private function isDue(TelemetrySettings $settings, \DateTimeImmutable $now): bool
	{
		$last = $settings->getLastReportSucceededAt();
		if (null === $last) {
			return true;
		}

		$minIntervalSeconds = TelemetrySettings::CADENCE_WEEKLY === $settings->getReportCadence() ?
			7 * 86400 - 3600 :
			86400 - 3600;

		return ($now->getTimestamp() - $last->getTimestamp()) >= $minIntervalSeconds;
	}
}
