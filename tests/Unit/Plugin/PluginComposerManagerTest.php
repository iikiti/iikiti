<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin;

use iikiti\CMS\Plugin\Composer\PluginComposerManager;
use iikiti\CMS\Plugin\Composer\PluginComposerRunnerInterface;
use iikiti\CMS\Plugin\Exception\InvalidManifestException;
use iikiti\CMS\Plugin\Exception\PluginDependencyException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PluginComposerManagerTest extends TestCase
{
	private string $tempDir;

	#[\Override]
	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-composer-test-'.bin2hex(random_bytes(6));
		mkdir($this->tempDir.'/vendor/composer', 0o775, true);
		file_put_contents($this->tempDir.'/vendor/composer/installed.json', json_encode([
			'packages' => [
				['name' => 'symfony/http-client', 'version' => '8.2.1'],
			],
		], JSON_THROW_ON_ERROR));
	}

	#[\Override]
	protected function tearDown(): void
	{
		new Filesystem()->remove($this->tempDir);
	}

	public function testValidatorRejectsThirdPartyWithoutOptInAndDangerousConstraints(): void
	{
		$validator = new PluginValidator();
		$manifest = $this->makeManifest('third-party', ['vendor/pkg' => '^1.0']);

		$this->expectException(SecurityViolationException::class);
		$validator->validateComposerRequire($manifest, PluginSource::ThirdParty, false);
	}

	public function testValidatorRejectsInvalidPackageNameAndDevConstraint(): void
	{
		$validator = new PluginValidator();
		$badName = $this->makeManifest('bad-name', ['--flag/evil' => '^1.0']);
		try {
			$validator->validateComposerRequire($badName, PluginSource::BuiltIn, false);
			self::fail('Expected InvalidManifestException');
		} catch (InvalidManifestException) {
			self::addToAssertionCount(1);
		}

		$badConstraint = $this->makeManifest('bad-ver', ['vendor/pkg' => 'dev-main']);
		$this->expectException(InvalidManifestException::class);
		$validator->validateComposerRequire($badConstraint, PluginSource::BuiltIn, false);
	}

	public function testSyncInstallsReconcilesRootAndPrunesWhenDeactivated(): void
	{
		$calls = 0;
		$runner = new class($calls) implements PluginComposerRunnerInterface {
			public function __construct(public int &$calls)
			{
			}

			#[\Override]
			public function runUpdate(string $workingDir, string $cacheDir): array
			{
				++$this->calls;
				@mkdir($workingDir.'/vendor', 0o775, true);
				file_put_contents($workingDir.'/vendor/autoload.php', "<?php\n");

				return ['exitCode' => 0, 'output' => 'ok', 'errorOutput' => ''];
			}
		};

		$manager = new PluginComposerManager($this->tempDir, new PluginValidator(), $runner, null, null, true, false);
		$pluginA = $this->makeManifest('plugin-a', ['paypal/paypal-server-sdk' => '^2.4', 'symfony/http-client' => '^8.2']);

		$res = $manager->syncForActivePlugins(['plugin-a' => ['manifest' => $pluginA, 'source' => PluginSource::BuiltIn]]);
		self::assertTrue($res->didMutate());
		self::assertSame(['paypal/paypal-server-sdk' => '^2.4'], $res->requiredPackages);
		self::assertSame(1, $calls);

		// Hash no-op on second sync.
		$res2 = $manager->syncForActivePlugins(['plugin-a' => ['manifest' => $pluginA, 'source' => PluginSource::BuiltIn]]);
		self::assertFalse($res2->didMutate());
		self::assertSame(1, $calls);

		// Deactivating last plugin prunes cms/extensions/vendor/ cleanly without calling Composer.
		$res3 = $manager->syncForActivePlugins([]);
		self::assertTrue($res3->pruned);
		self::assertDirectoryDoesNotExist($this->tempDir.'/cms/extensions/vendor');
		self::assertSame(1, $calls);
	}

	public function testFailedComposerRunRollsBackAndThrows(): void
	{
		$runner = new class implements PluginComposerRunnerInterface {
			#[\Override]
			public function runUpdate(string $workingDir, string $cacheDir): array
			{
				return ['exitCode' => 2, 'output' => '', 'errorOutput' => 'Solver error'];
			}
		};

		$manager = new PluginComposerManager($this->tempDir, new PluginValidator(), $runner, null, null, true, false);
		$pluginA = $this->makeManifest('plugin-a', ['square/square' => '^47.1']);

		try {
			$manager->syncForActivePlugins(['plugin-a' => ['manifest' => $pluginA, 'source' => PluginSource::BuiltIn]]);
			self::fail('Expected PluginDependencyException');
		} catch (PluginDependencyException) {
			self::assertFileDoesNotExist($this->tempDir.'/cms/extensions/composer.json');
		}
	}

	public function testAutoManageDisabledFailsClosedWhenPackageMissing(): void
	{
		$runner = new class implements PluginComposerRunnerInterface {
			#[\Override]
			public function runUpdate(string $workingDir, string $cacheDir): array
			{
				return ['exitCode' => 0, 'output' => '', 'errorOutput' => ''];
			}
		};

		$manager = new PluginComposerManager($this->tempDir, new PluginValidator(), $runner, null, null, false, false);
		$pluginA = $this->makeManifest('plugin-a', ['square/square' => '^47.1']);

		$this->expectException(PluginDependencyException::class);
		$manager->syncForActivePlugins(['plugin-a' => ['manifest' => $pluginA, 'source' => PluginSource::BuiltIn]]);
	}

	/**
	 * @param array<string, string> $composerRequire
	 */
	private function makeManifest(string $slug, array $composerRequire): PluginManifest
	{
		return PluginManifest::fromArray([
			'name' => $slug,
			'slug' => $slug,
			'namespace' => 'Acme\\Test',
			'bundle_class' => 'Acme\\Test\\TestBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
			'composer_require' => $composerRequire,
		]);
	}
}
