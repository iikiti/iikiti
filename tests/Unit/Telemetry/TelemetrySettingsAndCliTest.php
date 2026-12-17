<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\Extension\Telemetry\Api\TelemetryAdminApi;
use iikiti\Extension\Telemetry\Command\TelemetryIndexesCommand;
use iikiti\Extension\Telemetry\Command\TelemetryQueryInsightsCommand;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Otel\ExporterFactory;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\Otel\MeterProviderFactory;
use iikiti\Extension\Telemetry\Report\AnonymousReportBuilder;
use iikiti\Extension\Telemetry\Repository\TelemetrySettingsRepository;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use iikiti\Extension\Telemetry\Settings\TelemetrySettingsStorageAdapter;
use iikiti\Extension\Telemetry\TelemetryGate;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;

final class TelemetrySettingsAndCliTest extends TestCase
{
	public function testStorageAdapterDelegatesToManagerInvalidatesCacheAndEnforcesCap(): void
	{
		$existing = new TelemetrySettings()->
			setInstallId('11111111-2222-4333-8444-555555555555')->
			setAnonymousReportEnabled(false)->
			setQueryTelemetryEnabled(false);

		$repo = self::createStub(TelemetrySettingsRepository::class);
		$repo->method('findGlobal')->willReturn($existing);

		$em = self::createStub(\Doctrine\ORM\EntityManagerInterface::class);
		$cache = new ArrayAdapter();
		$item = $cache->getItem('iikiti_telemetry.query_telemetry_enabled');
		$item->set(false);
		$cache->save($item);

		$manager = new TelemetrySettingsManager('api', $repo, $em, $cache);
		$adapter = new TelemetrySettingsStorageAdapter($manager);
		$schema = new SettingsSchema('plugin.iikiti-telemetry', 'Telemetry', [SettingsScope::Application], []);

		$adapter->write($schema, SettingsScope::Application, 0, [
			'queryTelemetryEnabled' => true,
			'optedOutPlugins' => ['acme-bookings'],
		]);

		self::assertTrue($existing->isQueryTelemetryEnabled());
		self::assertSame(['acme-bookings'], $existing->getOptedOutPlugins());
		self::assertFalse($cache->getItem('iikiti_telemetry.query_telemetry_enabled')->isHit());

		// Over 200 opted-out plugins rejected.
		$tooMany = array_map(static fn (int $i): string => 'plugin-'.$i, range(1, 201));
		$this->expectException(\InvalidArgumentException::class);
		$adapter->write($schema, SettingsScope::Application, 0, ['optedOutPlugins' => $tooMany]);
	}

	public function testAdminApiRecordsTrueBeforeStateAndCliCommandsRenderJson(): void
	{
		$existing = new TelemetrySettings()->
			setInstallId('11111111-2222-4333-8444-555555555555')->
			setAnonymousReportEnabled(false)->
			setQueryTelemetryEnabled(false)->
			setPluginTelemetrySharingEnabled(true)->
			setOptedOutPlugins([]);

		$repo = self::createStub(TelemetrySettingsRepository::class);
		$repo->method('findGlobal')->willReturn($existing);
		$em = self::createStub(\Doctrine\ORM\EntityManagerInterface::class);
		$manager = new TelemetrySettingsManager('api', $repo, $em);

		$capturedBefore = null;
		$capturedAfter = null;
		$capturedSiteId = null;
		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::once())->method('record')->willReturnCallback(
			static function (
				string $summary,
				string $action,
				string $objectType,
				int|string|null $objectId = null,
				?array $beforeState = null,
				?array $afterState = null,
				array $details = [],
				?int $siteId = null,
			) use (&$capturedBefore, &$capturedAfter, &$capturedSiteId): void {
				$capturedBefore = $beforeState;
				$capturedAfter = $afterState;
				$capturedSiteId = $siteId;
			},
		);

		$config = new TelemetryConfig(enabled: false);
		$api = new TelemetryAdminApi(
			new TelemetryGate($config, 'consumer'),
			$config,
			new Instruments(new MeterProviderFactory(new ExporterFactory($config))),
			$manager,
			new AnonymousReportBuilder($manager, new AttributeSanitizer()),
			$audit,
		);

		$api->updateSettings([
			'query_telemetry_enabled' => true,
			'opted_out_plugins' => ['acme-bookings'],
		]);

		self::assertSame(0, $capturedSiteId);
		self::assertIsArray($capturedBefore);
		self::assertIsArray($capturedAfter);
		self::assertFalse($capturedBefore['query_telemetry_enabled']);
		self::assertTrue($capturedAfter['query_telemetry_enabled']);
		self::assertSame([], $capturedBefore['opted_out_plugins']);
		self::assertSame(['acme-bookings'], $capturedAfter['opted_out_plugins']);

		// CLI commands render valid JSON cleanly.
		$insightsTester = new CommandTester(new TelemetryQueryInsightsCommand($api));
		self::assertSame(0, $insightsTester->execute(['--json' => true]));
		$decoded = json_decode($insightsTester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
		self::assertIsArray($decoded);
		self::assertArrayHasKey('shapes', $decoded);

		$indexesTester = new CommandTester(new TelemetryIndexesCommand($api));
		self::assertSame(0, $indexesTester->execute(['--json' => true]));
		$decodedIdx = json_decode($indexesTester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
		self::assertIsArray($decodedIdx);
		self::assertArrayHasKey('indexes', $decodedIdx);
	}
}
