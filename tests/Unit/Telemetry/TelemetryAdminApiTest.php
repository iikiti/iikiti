<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Telemetry\AnonymousTelemetryContributorInterface;
use iikiti\Extension\Telemetry\Api\TelemetryAdminApi;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Otel\ExporterFactory;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\Otel\MeterProviderFactory;
use iikiti\Extension\Telemetry\Report\AnonymousReportBuilder;
use iikiti\Extension\Telemetry\Repository\TelemetrySettingsRepository;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use iikiti\Extension\Telemetry\TelemetryGate;
use PHPUnit\Framework\TestCase;

final class TelemetryAdminApiTest extends TestCase
{
	public function testStatusRedactsSecretsAndNeverInvokesContributors(): void
	{
		$config = new TelemetryConfig(
			enabled: true,
			otlpEndpoint: 'https://collector.example.com:4318',
			otlpHeadersRaw: 'Authorization=Bearer super-secret-token',
		);
		$settings = (new TelemetrySettings())->
			setInstallId('11111111-2222-4333-8444-555555555555')->
			setAnonymousReportEnabled(false)->
			setReportCadence(TelemetrySettings::CADENCE_DAILY);

		$repo = self::createStub(TelemetrySettingsRepository::class);
		$repo->method('findGlobal')->willReturn($settings);
		$em = self::createStub(EntityManagerInterface::class);
		$manager = new TelemetrySettingsManager('api', $repo, $em);

		$contributor = new class implements AnonymousTelemetryContributorInterface {
			public bool $called = false;

			public function getPluginSlug(): string
			{
				return 'iikiti-webhooks';
			}

			public function collect(): array
			{
				$this->called = true;

				return ['count' => 1];
			}
		};

		$builder = new AnonymousReportBuilder($manager, new AttributeSanitizer(), null, null, null, [$contributor]);
		$providerFactory = new MeterProviderFactory(new ExporterFactory($config));
		$api = new TelemetryAdminApi(
			new TelemetryGate($config, 'consumer'),
			$config,
			new Instruments($providerFactory),
			$manager,
			$builder,
		);

		$status = $api->getStatus();
		self::assertFalse($contributor->called);
		self::assertSame('https://collector.example.com:4318', $status['otlp']['endpoint']);
		self::assertTrue($status['otlp']['has_headers']);
		self::assertStringNotContainsString('super-secret-token', (string) json_encode($status));
	}

	public function testUpdateSettingsEnforcesAllowlistAndRejectsInvalidInput(): void
	{
		$settings = (new TelemetrySettings())->
			setInstallId('11111111-2222-4333-8444-555555555555')->
			setAnonymousReportEnabled(false)->
			setReportCadence(TelemetrySettings::CADENCE_DAILY);

		$repo = self::createStub(TelemetrySettingsRepository::class);
		$repo->method('findGlobal')->willReturn($settings);
		$em = self::createStub(EntityManagerInterface::class);
		$manager = new TelemetrySettingsManager('api', $repo, $em);
		$config = new TelemetryConfig(enabled: false);
		$api = new TelemetryAdminApi(
			new TelemetryGate($config, 'consumer'),
			$config,
			new Instruments(new MeterProviderFactory(new ExporterFactory($config))),
			$manager,
			new AnonymousReportBuilder($manager, new AttributeSanitizer()),
		);

		$updated = $api->updateSettings([
			'anonymous_report_enabled' => true,
			'report_cadence' => 'weekly',
		]);

		self::assertTrue($updated['anonymous_report_enabled']);
		self::assertSame('weekly', $updated['report_cadence']);
		self::assertSame('11111111-2222-4333-8444-555555555555', $updated['install_id']);

		try {
			$api->updateSettings(['install_id' => 'attacker-overwritten-id']);
			self::fail('Expected unknown key to be rejected.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('Unknown telemetry setting', $e->getMessage());
		}

		$this->expectException(\InvalidArgumentException::class);
		$api->updateSettings(['report_cadence' => 'hourly']);
	}
}
