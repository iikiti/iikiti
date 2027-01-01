<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Driver\Statement as DriverStatement;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Doctrine\QueryTelemetryMiddleware;
use iikiti\Extension\Telemetry\Doctrine\QueryTelemetryRuntimeState;
use iikiti\Extension\Telemetry\Listener\QueryTelemetryActivationListener;
use iikiti\Extension\Telemetry\Query\QueryPatternBuffer;
use iikiti\Extension\Telemetry\Query\SqlShapeNormalizer;
use iikiti\Extension\Telemetry\Repository\TelemetrySettingsRepository;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class QueryTelemetryMiddlewareAndListenerTest extends TestCase
{
	public function testMiddlewareCapturesOnlyWhenActiveAndUnpaused(): void
	{
		$state = new QueryTelemetryRuntimeState();
		$buffer = new QueryPatternBuffer(new SqlShapeNormalizer());
		$middleware = new QueryTelemetryMiddleware($state, $buffer);

		$resultStub = self::createStub(DriverResult::class);
		$stmtStub = self::createStub(DriverStatement::class);
		$stmtStub->method('execute')->willReturn($resultStub);

		$connStub = self::createStub(DriverConnection::class);
		$connStub->method('query')->willReturn($resultStub);
		$connStub->method('exec')->willReturn(1);
		$connStub->method('prepare')->willReturn($stmtStub);

		$driverStub = self::createStub(Driver::class);
		$driverStub->method('connect')->willReturn($connStub);

		$wrappedConn = $middleware->wrap($driverStub)->connect([]);

		// Inactive: records nothing.
		$wrappedConn->query('SELECT id FROM objects WHERE site_id = 1');
		$wrappedConn->prepare('SELECT id FROM objects WHERE site_id = 2')->execute();
		self::assertSame([], $buffer->getBuffered());

		// Active with 100% sample rate: records query(), exec(), and prepare()->execute().
		$state->activate(1.0, 50, ['page']);
		$wrappedConn->query("SELECT id FROM objects WHERE site_id = 1 AND object_type = 'page'");
		$wrappedConn->exec('DELETE FROM audit_logs WHERE id = 5');
		$wrappedConn->prepare('UPDATE objects SET title = ? WHERE id = ?')->execute();
		self::assertCount(3, $buffer->drain());

		// Paused (re-entrancy guard): records nothing.
		$state->pause();
		$wrappedConn->query('SELECT id FROM objects WHERE site_id = 1');
		self::assertSame([], $buffer->getBuffered());
		$state->resume();

		// Reset clears state.
		$state->reset();
		self::assertFalse($state->isActive());
		self::assertSame([], $state->getKnownDiscriminators());
	}

	public function testActivationListenerRespectsRolePluginAndSettingsAndLazyEm(): void
	{
		$state = new QueryTelemetryRuntimeState();
		$config = new TelemetryConfig(querySampleRate: 0.25, querySlowMs: 40);

		$cache = new ArrayAdapter();
		$item = $cache->getItem('iikiti_telemetry.query_telemetry_enabled');
		$item->set(true);
		$cache->save($item);

		$settingsManager = new TelemetrySettingsManager('api', self::createStub(TelemetrySettingsRepository::class), null, $cache);

		$emCalled = false;
		$meta = self::createStub(ClassMetadata::class);
		$meta->discriminatorMap = ['page' => 'App\\Page', 'user' => 'App\\User'];
		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getClassMetadata')->willReturn($meta);
		$emProvider = static function () use (&$emCalled, $em): EntityManagerInterface {
			$emCalled = true;

			return $em;
		};

		// Consumer role never activates and never invokes lazy EM closure.
		$consumerListener = new QueryTelemetryActivationListener('consumer', $state, $config, $settingsManager, null, $emProvider);
		$consumerListener->onConsoleCommand(new ConsoleCommandEvent(new Command('test'), new ArrayInput([]), new NullOutput()));
		self::assertFalse($state->isActive());
		self::assertFalse($emCalled);

		// Enabled setting activates with sorted discriminators.
		$apiListener = new QueryTelemetryActivationListener('api', $state, $config, $settingsManager, null, $emProvider);
		$apiListener->onConsoleCommand(new ConsoleCommandEvent(new Command('test'), new ArrayInput([]), new NullOutput()));
		self::assertTrue($state->isActive());
		self::assertTrue($emCalled);
		self::assertSame(['page', 'user'], $state->getKnownDiscriminators());
	}

	public function testWarmDisabledCacheShortCircuitsWithoutInstantiatingLazyServices(): void
	{
		$state = new QueryTelemetryRuntimeState();
		$config = new TelemetryConfig(querySampleRate: 0.25, querySlowMs: 40);

		$cache = new ArrayAdapter();
		$item = $cache->getItem(TelemetrySettingsManager::QUERY_CACHE_KEY);
		$item->set(false);
		$cache->save($item);

		$settingsCalled = false;
		$checkerCalled = false;
		$emCalled = false;

		$listener = new QueryTelemetryActivationListener(
			'api',
			$state,
			$config,
			static function () use (&$settingsCalled, $cache): TelemetrySettingsManager {
				$settingsCalled = true;

				return new TelemetrySettingsManager('api', null, null, $cache);
			},
			static function () use (&$checkerCalled): PluginActivationChecker {
				$checkerCalled = true;

				throw new \RuntimeException('PluginActivationChecker should not be instantiated on warm opt-out.');
			},
			static function () use (&$emCalled): EntityManagerInterface {
				$emCalled = true;

				throw new \RuntimeException('EntityManager should not be instantiated on warm opt-out.');
			},
			$cache,
		);

		$listener->onConsoleCommand(new ConsoleCommandEvent(new Command('test'), new ArrayInput([]), new NullOutput()));

		self::assertFalse($state->isActive());
		self::assertFalse($settingsCalled);
		self::assertFalse($checkerCalled);
		self::assertFalse($emCalled);
	}

	public function testCacheMissChecksPluginActivationBeforeSettingsAndEntityManager(): void
	{
		$state = new QueryTelemetryRuntimeState();
		$config = new TelemetryConfig(querySampleRate: 0.25, querySlowMs: 40);
		$cache = new ArrayAdapter();

		$settingsCalled = false;
		$checkerCalled = false;
		$emCalled = false;

		$registry = new PluginRegistry([
			'iikiti-telemetry' => [
				'manifest' => PluginManifest::fromArray([
					'slug' => 'iikiti-telemetry',
					'name' => 'iikiti Telemetry',
					'version' => '1.0.0',
					'iikiti_version' => '>=1.0.0',
					'namespace' => 'iikiti\\Extension\\Telemetry',
					'bundle_class' => 'iikiti\\Extension\\Telemetry\\TelemetryBundle',
					'activation_mode' => PluginManifest::ACTIVATION_OPT_IN,
					'scope' => PluginManifest::SCOPE_APPLICATION,
					'primary_category' => 'telemetry',
				]),
				'path' => __DIR__,
			],
		]);
		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class));

		$listener = new QueryTelemetryActivationListener(
			'api',
			$state,
			$config,
			static function () use (&$settingsCalled, $cache): TelemetrySettingsManager {
				$settingsCalled = true;

				return new TelemetrySettingsManager('api', null, null, $cache);
			},
			static function () use (&$checkerCalled, $checker): PluginActivationChecker {
				$checkerCalled = true;

				return $checker;
			},
			static function () use (&$emCalled): EntityManagerInterface {
				$emCalled = true;

				throw new \RuntimeException('EntityManager should not be instantiated when plugin is inactive.');
			},
			$cache,
		);

		$listener->onConsoleCommand(new ConsoleCommandEvent(new Command('test'), new ArrayInput([]), new NullOutput()));

		self::assertFalse($state->isActive());
		self::assertTrue($checkerCalled);
		self::assertFalse($settingsCalled);
		self::assertFalse($emCalled);
	}
}
