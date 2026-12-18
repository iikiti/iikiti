<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin;

use iikiti\CMS\Plugin\Exception\InvalidManifestException;
use iikiti\CMS\Plugin\Exception\PluginDependencyException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\Npm\PluginNpmManager;
use iikiti\CMS\Plugin\Npm\PluginNpmRunnerInterface;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PluginNpmManagerTest extends TestCase
{
	private string $tempDir;

	#[\Override]
	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-npm-test-'.bin2hex(random_bytes(6));
		mkdir($this->tempDir.'/node_modules/dompurify', 0o775, true);
		file_put_contents($this->tempDir.'/package.json', json_encode([
			'dependencies' => ['dompurify' => '^3.5.1'],
		], JSON_THROW_ON_ERROR));
		file_put_contents($this->tempDir.'/node_modules/dompurify/package.json', json_encode([
			'name' => 'dompurify',
			'version' => '3.5.1',
		], JSON_THROW_ON_ERROR));
	}

	#[\Override]
	protected function tearDown(): void
	{
		new Filesystem()->remove($this->tempDir);
	}

	public function testValidatorRejectsThirdPartyAndUnsafeNpmSpecs(): void
	{
		$validator = new PluginValidator();
		$thirdParty = $this->makeManifest('third-party', ['chart.js' => '^4.4.0']);

		try {
			$validator->validateNpmRequire($thirdParty, PluginSource::ThirdParty, false);
			self::fail('Expected SecurityViolationException');
		} catch (SecurityViolationException) {
			self::addToAssertionCount(1);
		}

		$tarball = $this->makeManifest('bad-spec', ['evil-pkg' => 'https://evil.example/pkg.tgz']);
		$this->expectException(InvalidManifestException::class);
		$validator->validateNpmRequire($tarball, PluginSource::BuiltIn, false);
	}

	public function testSyncWritesNpmrcInstallsAndPrunesWhenDeactivated(): void
	{
		$calls = 0;
		$runner = new class($calls) implements PluginNpmRunnerInterface {
			public function __construct(public int &$calls)
			{
			}

			#[\Override]
			public function runInstall(string $workingDir, string $cacheDir): array
			{
				++$this->calls;
				@mkdir($workingDir.'/node_modules/chart.js', 0o775, true);
				file_put_contents($workingDir.'/node_modules/chart.js/package.json', '{"name":"chart.js","version":"4.4.1"}');

				return ['exitCode' => 0, 'output' => 'ok', 'errorOutput' => ''];
			}
		};

		$manager = new PluginNpmManager($this->tempDir, new PluginValidator(), $runner, null, null, true, false);
		$plugin = $this->makeManifest('charts-plugin', ['chart.js' => '^4.4.0', 'dompurify' => '^3.5.0']);

		$res = $manager->syncForActivePlugins(['charts-plugin' => ['manifest' => $plugin, 'source' => PluginSource::BuiltIn]]);
		self::assertTrue($res->didMutate());
		self::assertSame(['chart.js' => '^4.4.0'], $res->requiredPackages);
		self::assertFileExists($this->tempDir.'/cms/extensions/.npmrc');
		self::assertStringContainsString('ignore-scripts=true', (string) file_get_contents($this->tempDir.'/cms/extensions/.npmrc'));

		// Hash no-op on second sync.
		$res2 = $manager->syncForActivePlugins(['charts-plugin' => ['manifest' => $plugin, 'source' => PluginSource::BuiltIn]]);
		self::assertFalse($res2->didMutate());
		self::assertSame(1, $calls);

		// Deactivating prunes cms/extensions/node_modules/ cleanly.
		$res3 = $manager->syncForActivePlugins([]);
		self::assertTrue($res3->pruned);
		self::assertDirectoryDoesNotExist($this->tempDir.'/cms/extensions/node_modules');
		self::assertSame(1, $calls);
	}

	public function testAutoManageDisabledFailsClosedWhenJsPackageMissing(): void
	{
		$runner = new class implements PluginNpmRunnerInterface {
			#[\Override]
			public function runInstall(string $workingDir, string $cacheDir): array
			{
				return ['exitCode' => 0, 'output' => '', 'errorOutput' => ''];
			}
		};

		$manager = new PluginNpmManager($this->tempDir, new PluginValidator(), $runner, null, null, false, false);
		$plugin = $this->makeManifest('charts-plugin', ['chart.js' => '^4.4.0']);

		$this->expectException(PluginDependencyException::class);
		$manager->syncForActivePlugins(['charts-plugin' => ['manifest' => $plugin, 'source' => PluginSource::BuiltIn]]);
	}

	/**
	 * @param array<string, string> $npmRequire
	 */
	private function makeManifest(string $slug, array $npmRequire): PluginManifest
	{
		return PluginManifest::fromArray([
			'name' => $slug,
			'slug' => $slug,
			'namespace' => 'Acme\\Test',
			'bundle_class' => 'Acme\\Test\\TestBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
			'npm_require' => $npmRequire,
		]);
	}
}
