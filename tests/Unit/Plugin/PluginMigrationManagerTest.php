<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin;

use iikiti\CMS\Plugin\Exception\PluginDependencyException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\Migration\PluginMigrationManager;
use iikiti\CMS\Plugin\Migration\PluginMigrationRunnerInterface;
use iikiti\CMS\Plugin\PluginManifest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PluginMigrationManagerTest extends TestCase
{
	private string $tempDir;

	#[\Override]
	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-mig-test-'.bin2hex(random_bytes(6));
		mkdir($this->tempDir.'/migrations', 0o775, true);
	}

	#[\Override]
	protected function tearDown(): void
	{
		new Filesystem()->remove($this->tempDir);
	}

	public function testNoOpWhenPluginHasNoMigrationsDir(): void
	{
		new Filesystem()->remove($this->tempDir.'/migrations');
		$runner = $this->createMockRunner([], []);
		$manager = new PluginMigrationManager($runner);

		$res = $manager->migrateUp($this->makeManifest(), $this->tempDir);
		self::assertFalse($res->didExecute());
	}

	public function testRejectsMismatchedMigrationNamespace(): void
	{
		file_put_contents($this->tempDir.'/migrations/Version20261213000001.php', "<?php\nnamespace DoctrineMigrations;\nclass Version20261213000001 {}\n");
		$runner = $this->createMockRunner([], []);
		$manager = new PluginMigrationManager($runner);

		$this->expectException(SecurityViolationException::class);
		$manager->migrateUp($this->makeManifest(), $this->tempDir);
	}

	public function testAutoRunDisabledFailsClosedWhenPendingMigrationsExist(): void
	{
		file_put_contents($this->tempDir.'/migrations/Version20261213000001.php', "<?php\nnamespace Acme\\Demo\\Migrations;\nclass Version20261213000001 {}\n");
		$runner = $this->createMockRunner(['Acme\\Demo\\Migrations\\Version20261213000001'], []);
		$manager = new PluginMigrationManager($runner, null, null, false);

		$this->expectException(PluginDependencyException::class);
		$manager->migrateUp($this->makeManifest(), $this->tempDir, dryRun: false, isAuto: true);
	}

	public function testMigrateUpAndDownDelegateToNamespaceScopedRunner(): void
	{
		file_put_contents($this->tempDir.'/migrations/Version20261213000001.php', "<?php\nnamespace Acme\\Demo\\Migrations;\nclass Version20261213000001 {}\n");
		$runner = $this->createMockRunner(['Acme\\Demo\\Migrations\\Version20261213000001'], []);
		$manager = new PluginMigrationManager($runner, null, null, true);

		$up = $manager->migrateUp($this->makeManifest(), $this->tempDir);
		self::assertSame(['Acme\\Demo\\Migrations\\Version20261213000001'], $up->executedVersions);

		$down = $manager->migrateDown($this->makeManifest(), $this->tempDir);
		self::assertSame(['Acme\\Demo\\Migrations\\Version20261213000001'], $down->executedVersions);
	}

	/**
	 * @param list<string> $pending
	 * @param list<string> $executed
	 */
	private function createMockRunner(array $pending, array $executed): PluginMigrationRunnerInterface
	{
		return new class($pending, $executed) implements PluginMigrationRunnerInterface {
			/**
			 * @param list<string> $pending
			 * @param list<string> $executed
			 */
			public function __construct(private array $pending, private array $executed)
			{
			}

			#[\Override]
			public function getStatus(string $namespace, string $migrationsDir): array
			{
				return [
					'available' => array_values(array_unique(array_merge($this->executed, $this->pending))),
					'executed' => $this->executed,
					'pending' => $this->pending,
				];
			}

			#[\Override]
			public function migrateUp(string $namespace, string $migrationsDir, bool $dryRun = false): array
			{
				$ran = $this->pending;
				if (!$dryRun) {
					$this->executed = array_values(array_unique(array_merge($this->executed, $ran)));
					$this->pending = [];
				}

				return $ran;
			}

			#[\Override]
			public function migrateDown(string $namespace, string $migrationsDir, bool $dryRun = false): array
			{
				$reverted = array_reverse($this->executed);
				if (!$dryRun) {
					$this->pending = array_values(array_unique(array_merge($this->pending, $reverted)));
					$this->executed = [];
				}

				return $reverted;
			}

			#[\Override]
			public function previewUp(string $namespace, string $migrationsDir): array
			{
				$preview = [];
				foreach ($this->pending as $ver) {
					$preview[$ver] = ['-- dry-run '.$ver];
				}

				return $preview;
			}

			#[\Override]
			public function migrateDownVersions(string $namespace, string $migrationsDir, array $versions, bool $dryRun = false): array
			{
				$reverted = array_values(array_intersect($this->executed, $versions));
				if (!$dryRun && [] !== $reverted) {
					$this->executed = array_values(array_diff($this->executed, $reverted));
					$this->pending = array_values(array_unique(array_merge($this->pending, $reverted)));
				}

				return $reverted;
			}
		};
	}

	private function makeManifest(): PluginManifest
	{
		return PluginManifest::fromArray([
			'name' => 'Demo Plugin',
			'slug' => 'demo-plugin',
			'namespace' => 'Acme\\Demo',
			'bundle_class' => 'Acme\\Demo\\DemoBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
		]);
	}
}
