<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Telemetry\AnonymousTelemetryContributorInterface;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Report\AnonymousReportBuilder;
use iikiti\Extension\Telemetry\Report\AnonymousReportSender;
use iikiti\Extension\Telemetry\Repository\TelemetrySettingsRepository;
use iikiti\Extension\Telemetry\Rollup\RollupBuffer;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RollupAndAnonymousReportTest extends TestCase
{
	public function testRollupBufferSkipsConsumerAndZeroQueriesWhenOptedOut(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::never())->method('executeStatement');

		$cache = new ArrayAdapter();
		$item = $cache->getItem('iikiti_telemetry.anon_report_enabled');
		$item->set(false);
		$cache->save($item);

		$repo = self::createStub(TelemetrySettingsRepository::class);
		$manager = new TelemetrySettingsManager('api', $repo, null, $cache);

		$buffer = new RollupBuffer('api', $manager, $connection);
		$buffer->increment('http_requests', 25.0);
		$buffer->flush();

		$consumerManager = new TelemetrySettingsManager('consumer');
		$consumerBuffer = new RollupBuffer('consumer', $consumerManager, $connection);
		$consumerBuffer->increment('http_requests', 12.0);
		self::assertSame([], $consumerBuffer->getBuffered());
	}

	public function testAnonymousReportBuilderIsolatesFaultyContributorsAndSanitizesPii(): void
	{
		$settings = (new TelemetrySettings())->
			setInstallId('11111111-2222-4333-8444-555555555555')->
			setAnonymousReportEnabled(true)->
			setReportCadence(TelemetrySettings::CADENCE_DAILY);

		$faulty = new class implements AnonymousTelemetryContributorInterface {
			public function getPluginSlug(): string
			{
				return 'faulty-plugin';
			}

			public function collect(): array
			{
				throw new \RuntimeException('db error');
			}
		};

		$webhooks = new class implements AnonymousTelemetryContributorInterface {
			public function getPluginSlug(): string
			{
				return 'iikiti-webhooks';
			}

			public function collect(): array
			{
				return [
					'deliveries_24h' => 42,
					'Bad-Key' => 1,
					'ip' => '192.168.1.1',
					'url' => 'https://secret.example.com/hook',
				];
			}
		};

		$builder = new AnonymousReportBuilder(
			new TelemetrySettingsManager('api'),
			new AttributeSanitizer(),
			null,
			null,
			null,
			[$faulty, $webhooks],
			new MockClock('2026-12-05T12:00:00+00:00'),
		);

		$payload = $builder->build($settings);

		self::assertSame(1, $payload['schema_version']);
		self::assertSame('11111111-2222-4333-8444-555555555555', $payload['install_id']);
		self::assertSame('daily', $payload['cadence']);
		self::assertArrayNotHasKey('faulty-plugin', $payload['plugins']);
		self::assertSame([
			'deliveries_24h' => 42,
			'ip' => '_invalid',
			'url' => '_invalid',
		], $payload['plugins']['iikiti-webhooks']);

		// Bucket percentile estimation
		$buckets = [
			'b_10ms' => 50,
			'b_50ms' => 40,
			'b_100ms' => 5,
			'b_250ms' => 5,
			'b_500ms' => 0,
			'b_1000ms' => 0,
			'b_gt_1000ms' => 0,
		];
		self::assertSame(10.0, $builder->estimatePercentileMs($buckets, 0.50));
		self::assertSame(100.0, $builder->estimatePercentileMs($buckets, 0.95));
	}

	public function testAnonymousReportSenderSkipsGracefullyWhenEndpointUnsetAndSendsWhenSet(): void
	{
		$settings = (new TelemetrySettings())->
			setInstallId('11111111-2222-4333-8444-555555555555')->
			setAnonymousReportEnabled(true)->
			setReportCadence(TelemetrySettings::CADENCE_DAILY);

		$repo = self::createStub(TelemetrySettingsRepository::class);
		$repo->method('findGlobal')->willReturn($settings);
		$em = self::createStub(\Doctrine\ORM\EntityManagerInterface::class);
		$manager = new TelemetrySettingsManager('api', $repo, $em);
		$builder = new AnonymousReportBuilder($manager, new AttributeSanitizer());

		// 1. Unset endpoint -> skipped_no_endpoint
		$senderUnset = new AnonymousReportSender(
			new TelemetryConfig(enabled: false, remoteReportEndpoint: ''),
			$manager,
			$builder,
		);
		$resUnset = $senderUnset->sendIfDue();
		self::assertSame(AnonymousReportSender::STATUS_SKIPPED_NO_ENDPOINT, $resUnset['status']);

		// 2. Set endpoint -> POST JSON
		$mockClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
			self::assertSame('POST', $method);
			self::assertSame('https://telemetry.iikiti.com/v1/report', $url);

			return new MockResponse('{"ok":true}', ['http_code' => 202]);
		});

		$clock = new MockClock('2026-12-05T12:00:00+00:00');
		$senderSet = new AnonymousReportSender(
			new TelemetryConfig(enabled: false, remoteReportEndpoint: 'https://telemetry.iikiti.com/v1/report'),
			$manager,
			$builder,
			$mockClient,
			clock: $clock,
		);
		$resSent = $senderSet->sendIfDue();
		self::assertSame(AnonymousReportSender::STATUS_SENT, $resSent['status']);
		self::assertNotNull($settings->getLastReportSucceededAt());

		// 3. Immediately calling again respects daily cadence -> not_due
		$resNotDue = $senderSet->sendIfDue(ignoreCadence: false);
		self::assertSame(AnonymousReportSender::STATUS_NOT_DUE, $resNotDue['status']);
	}
}
