<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\External;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\External\Git\GitExternalPluginProvider;
use iikiti\CMS\Plugin\External\Git\GitReleaseClient;
use iikiti\CMS\Plugin\External\Git\GitRunnerInterface;
use iikiti\CMS\Plugin\External\Git\GitUrlValidator;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use iikiti\CMS\Plugin\External\Model\ExternalTrackingMode;
use iikiti\CMS\Plugin\External\VersionPolicyEvaluator;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

final class GitExternalPluginProviderTest extends TestCase
{
	private string $tempProjectDir;

	protected function setUp(): void
	{
		$this->tempProjectDir = sys_get_temp_dir().'/iikiti-ext-git-test-'.bin2hex(random_bytes(6));
		mkdir($this->tempProjectDir.'/'.PluginLoader::CACHE_DIR, 0o775, true);
	}

	protected function tearDown(): void
	{
		if (!is_dir($this->tempProjectDir)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->tempProjectDir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $item) {
			/** @var \SplFileInfo $item */
			$item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}
		@rmdir($this->tempProjectDir);
	}

	public function testResolvesTagWithExcludeMajorAndPackagesDeterministically(): void
	{
		$fakeRunner = new class implements GitRunnerInterface {
			public function lsRemote(string $repoUrl, ?string $httpOrigin, bool $heads, bool $tags, ?string $pattern, ?ExternalSourceCredentials $credentials, ?string $sshKnownHosts, ?string $resolvedIp = null, ?string $expectedHost = null): array
			{
				return [
					'refs' => [
						'refs/tags/v1.0.0' => '1111111111111111111111111111111111111111',
						'refs/tags/v1.4.0' => '2222222222222222222222222222222222222222',
						'refs/tags/v2.0.0' => '3333333333333333333333333333333333333333',
					],
					'learnedKnownHosts' => null,
				];
			}

			public function shallowClone(string $repoUrl, ?string $httpOrigin, string $ref, string $targetDir, ?ExternalSourceCredentials $credentials, ?string $sshKnownHosts, ?string $resolvedIp = null, ?string $expectedHost = null): array
			{
				mkdir($targetDir.'/.git', 0o775, true);
				file_put_contents($targetDir.'/.git/config', 'secret');
				file_put_contents($targetDir.'/plugin.json', json_encode([
					'name' => 'Acme Git Plugin',
					'slug' => 'acme-git-plugin',
					'namespace' => 'Acme\\Plugin\\GitPlugin',
					'bundle_class' => 'Acme\\Plugin\\GitPlugin\\GitPluginBundle',
					'version' => '1.4.0',
					'iikiti_version' => '^1.0',
					'primary_category' => 'content.widget',
				], JSON_THROW_ON_ERROR));

				return [
					'commitSha' => '2222222222222222222222222222222222222222',
					'learnedKnownHosts' => null,
				];
			}
		};

		$provider = new GitExternalPluginProvider(
			new GitUrlValidator('prod', ['github.com'], allowPrivateNetwork: true),
			$fakeRunner,
			new GitReleaseClient(new MockHttpClient(), allowPrivateNetwork: true),
			new VersionPolicyEvaluator(),
			$this->tempProjectDir,
		);

		$config = $provider->validateConfig([
			'repoUrl' => 'https://github.com/acme/acme-git-plugin.git',
			'trackingMode' => ExternalTrackingMode::Tag->value,
			'versionPolicy' => 'exclude_major',
		]);

		$target = $provider->resolveTarget($config, '1.2.0', null, null, null);
		self::assertSame('v1.4.0', $target->ref);
		self::assertSame('2.0.0', $target->blockedMajorVersion);

		$package1 = $provider->fetchPackage($config, $target, null);
		$package2 = $provider->fetchPackage($config, $target, null);
		self::assertSame('acme-git-plugin', $package1->slug);
		self::assertSame(PluginSource::ExternalGit, $package1->source);
		self::assertSame(PluginState::UnverifiedExternal, $package1->state);
		self::assertStringStartsWith('sha256:', (string) $package1->checksum);
		// Deterministic ZIP packaging must yield identical SHA-256 across separate clones.
		self::assertSame($package1->checksum, $package2->checksum);

		// Ensure .git was excluded from the archive.
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($package1->filePath));
		self::assertFalse($zip->locateName('.git/config'));
		self::assertNotFalse($zip->locateName('plugin.json'));
		$zip->close();
		@unlink($package1->filePath);
		@unlink($package2->filePath);
	}

	public function testRejectsReleaseModeOnGenericHost(): void
	{
		$provider = new GitExternalPluginProvider(
			new GitUrlValidator('prod', ['github.com'], allowPrivateNetwork: true),
			self::createStub(GitRunnerInterface::class),
			new GitReleaseClient(new MockHttpClient(), allowPrivateNetwork: true),
			new VersionPolicyEvaluator(),
			$this->tempProjectDir,
		);

		$this->expectException(PluginException::class);
		$provider->validateConfig([
			'repoUrl' => 'https://git.example.com/acme/repo.git',
			'trackingMode' => 'release',
		]);
	}
}
