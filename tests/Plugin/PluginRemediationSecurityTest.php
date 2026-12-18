<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use iikiti\CMS\Plugin\Composer\PluginComposerManager;
use iikiti\CMS\Plugin\Composer\PluginComposerRunnerInterface;
use iikiti\CMS\Plugin\Exception\InvalidManifestException;
use iikiti\CMS\Plugin\Exception\PluginDependencyException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\Migration\PluginMigrationManager;
use iikiti\CMS\Plugin\Migration\PluginMigrationRunnerInterface;
use iikiti\CMS\Plugin\Npm\PluginNpmManager;
use iikiti\CMS\Plugin\Npm\PluginNpmRunnerInterface;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PluginRemediationSecurityTest extends TestCase
{
	private string $tmpDir;

	protected function setUp(): void
	{
		$this->tmpDir = sys_get_temp_dir().'/iikiti-plugin-sec-'.bin2hex(random_bytes(6));
		mkdir($this->tmpDir, 0o775, true);
	}

	protected function tearDown(): void
	{
		new Filesystem()->remove($this->tmpDir);
	}

	public function testValidatorRejectsComposerAndNpmConstraintBypasses(): void
	{
		$validator = new PluginValidator();

		foreach (['1.x-dev', '^1.0 || *', '>=0.0.0', '1.0 as 2.0', '^1.0@alpha', '^1.0@beta'] as $badComposer) {
			$manifest = PluginManifest::fromArray([
				'slug' => 'acme-test',
				'name' => 'Acme Test',
				'version' => '1.0.0',
				'iikiti_version' => '^1.0',
				'primary_category' => 'testing.fixture',
				'namespace' => 'Acme\\Test',
				'bundle_class' => 'Acme\\Test\\TestBundle',
				'composer_require' => ['vendor/pkg' => $badComposer],
			]);
			try {
				$validator->validateComposerRequire($manifest, PluginSource::BuiltIn);
				self::fail(sprintf('Expected Composer constraint "%s" to be rejected.', $badComposer));
			} catch (InvalidManifestException) {
				$this->addToAssertionCount(1);
			}
		}

		foreach (['>=0.0.0', '^1.0 || >=0', 'git://example.com/repo.git', 'workspace:*', 'patch:foo', 'jsr:@std/path'] as $badNpm) {
			$manifest = PluginManifest::fromArray([
				'slug' => 'acme-test',
				'name' => 'Acme Test',
				'version' => '1.0.0',
				'iikiti_version' => '^1.0',
				'primary_category' => 'testing.fixture',
				'namespace' => 'Acme\\Test',
				'bundle_class' => 'Acme\\Test\\TestBundle',
				'npm_require' => ['lodash' => $badNpm],
			]);
			try {
				$validator->validateNpmRequire($manifest, PluginSource::BuiltIn);
				self::fail(sprintf('Expected npm constraint "%s" to be rejected.', $badNpm));
			} catch (InvalidManifestException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testMigrationManagerRejectsSubdirectoriesAndBracketedNamespaces(): void
	{
		$runner = self::createStub(PluginMigrationRunnerInterface::class);
		$manager = new PluginMigrationManager($runner, null, null, true);

		$pluginDir = $this->tmpDir.'/plugin-sub';
		mkdir($pluginDir.'/migrations/sub', 0o775, true);
		file_put_contents($pluginDir.'/migrations/sub/Version20261213000001.php', "<?php\nnamespace Acme\\Test\\Migrations;\nclass Version20261213000001 {}\n");

		$manifest = PluginManifest::fromArray([
			'slug' => 'acme-test',
			'name' => 'Acme Test',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
			'namespace' => 'Acme\\Test',
			'bundle_class' => 'Acme\\Test\\TestBundle',
		]);

		try {
			$manager->getStatus($manifest, $pluginDir);
			self::fail('Expected subdirectory in migrations/ to be rejected.');
		} catch (SecurityViolationException) {
			$this->addToAssertionCount(1);
		}

		$pluginDir2 = $this->tmpDir.'/plugin-multi-ns';
		mkdir($pluginDir2.'/migrations', 0o775, true);
		file_put_contents($pluginDir2.'/migrations/Version20261213000002.php', "<?php\nnamespace Acme\\Test\\Migrations { class A {} }\nnamespace Evil { class B {} }\n");

		try {
			$manager->getStatus($manifest, $pluginDir2);
			self::fail('Expected bracketed multi-namespace migration to be rejected.');
		} catch (SecurityViolationException) {
			$this->addToAssertionCount(1);
		}
	}

	public function testComposerManagerSkipsRootReplaceWildcards(): void
	{
		file_put_contents($this->tmpDir.'/composer.json', json_encode([
			'name' => 'root/app',
			'replace' => ['symfony/polyfill-php80' => '*', 'acme/self' => 'self.version', 'acme/pinned' => '1.2.3'],
		], JSON_THROW_ON_ERROR));

		$runner = self::createStub(PluginComposerRunnerInterface::class);
		$manager = new PluginComposerManager($this->tmpDir, new PluginValidator(), $runner, autoManage: false);
		$installed = $manager->readRootInstalled();

		self::assertArrayNotHasKey('symfony/polyfill-php80', $installed);
		self::assertArrayNotHasKey('acme/self', $installed);
		self::assertSame('1.2.3', $installed['acme/pinned'] ?? null);
	}

	public function testNpmManagerChecksSemverVersionWhenAutoManageDisabled(): void
	{
		$pkgDir = $this->tmpDir.'/cms/extensions/node_modules/chart.js';
		mkdir($pkgDir, 0o775, true);
		file_put_contents($pkgDir.'/package.json', json_encode(['name' => 'chart.js', 'version' => '3.9.1'], JSON_THROW_ON_ERROR));

		$runner = self::createStub(PluginNpmRunnerInterface::class);
		$manager = new PluginNpmManager($this->tmpDir, new PluginValidator(), $runner, autoManage: false);

		$manifest = PluginManifest::fromArray([
			'slug' => 'acme-charts',
			'name' => 'Acme Charts',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
			'namespace' => 'Acme\\Charts',
			'bundle_class' => 'Acme\\Charts\\ChartsBundle',
			'npm_require' => ['chart.js' => '^4.0'],
		]);

		$this->expectException(PluginDependencyException::class);
		$manager->syncForActivePlugins(['acme-charts' => ['manifest' => $manifest, 'source' => PluginSource::BuiltIn]]);
	}
}
