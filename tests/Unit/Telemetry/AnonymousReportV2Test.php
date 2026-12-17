<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use iikiti\CMS\Telemetry\AnonymousTelemetryContributorInterface;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Report\AnonymousReportBuilder;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class AnonymousReportV2Test extends TestCase
{
	public function testPerPluginAndGlobalOptOutNeverLeakOptedOutSlugs(): void
	{
		$c1 = new class implements AnonymousTelemetryContributorInterface {
			public function getPluginSlug(): string
			{
				return 'iikiti-webhooks';
			}

			public function collect(): array
			{
				return ['deliveries_24h' => 10];
			}
		};
		$c2 = new class implements AnonymousTelemetryContributorInterface {
			public function getPluginSlug(): string
			{
				return 'acme-bookings';
			}

			public function collect(): array
			{
				return ['bookings_24h' => 5];
			}
		};

		$builder = new AnonymousReportBuilder(
			new TelemetrySettingsManager('api'),
			new AttributeSanitizer(),
			null,
			null,
			null,
			[$c1, $c2],
			new MockClock('2026-12-17T12:00:00+00:00'),
		);

		// Per-plugin opt-out: acme-bookings omitted and never leaked in sharing_preferences.
		$settings = new TelemetrySettings()->
			setInstallId('11111111-2222-4333-8444-555555555555')->
			setAnonymousReportEnabled(true)->
			setPluginTelemetrySharingEnabled(true)->
			setOptedOutPlugins(['acme-bookings']);

		$payload = $builder->build($settings);
		self::assertSame(2, $payload['schema_version']);
		self::assertSame(['share_with_plugins' => true], $payload['sharing_preferences']);
		self::assertArrayHasKey('plugin_versions', $payload);
		self::assertArrayHasKey('iikiti-webhooks', $payload['plugins']);
		self::assertArrayNotHasKey('acme-bookings', $payload['plugins']);
		self::assertStringNotContainsString('acme-bookings', json_encode($payload, \JSON_THROW_ON_ERROR));

		// Global opt-out: all plugin contributions omitted.
		$globalOptOut = new TelemetrySettings()->
			setInstallId('11111111-2222-4333-8444-555555555555')->
			setAnonymousReportEnabled(true)->
			setPluginTelemetrySharingEnabled(false)->
			setOptedOutPlugins(['acme-bookings']);

		$payload2 = $builder->build($globalOptOut);
		self::assertSame(['share_with_plugins' => false], $payload2['sharing_preferences']);
		self::assertSame([], $payload2['plugins']);
		self::assertSame([], $payload2['enabled_plugins']);
		self::assertSame([], $payload2['plugin_versions']);
	}
}
