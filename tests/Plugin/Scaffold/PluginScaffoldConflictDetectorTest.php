<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Scaffold;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldConflictDetector;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldRequest;
use PHPUnit\Framework\TestCase;

final class PluginScaffoldConflictDetectorTest extends TestCase
{
	private string $tempDir;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-scaffold-conflict-'.bin2hex(random_bytes(6));
		mkdir($this->tempDir, 0o755, true);
	}

	protected function tearDown(): void
	{
		$this->removeDirectory($this->tempDir);
	}

	public function testPassesWhenNoConflictsExist(): void
	{
		file_put_contents($this->tempDir.'/composer.json', json_encode([
			'autoload' => [
				'psr-4' => [
					'iikiti\\CMS\\' => 'src/',
				],
			],
		], JSON_THROW_ON_ERROR));

		$detector = $this->createDetector();
		$request = new PluginScaffoldRequest(slug: 'iikiti-fresh-plugin');

		self::assertSame([], $detector->detect($request));
		$detector->assertNoConflicts($request);
	}

	public function testDetectsComposerPsr4NamespaceCollisionCaseInsensitively(): void
	{
		file_put_contents($this->tempDir.'/composer.json', json_encode([
			'autoload' => [
				'psr-4' => [
					'iikiti\\Extension\\CustomCss\\' => 'plugins/iikiti-custom-css/src/',
				],
			],
		], JSON_THROW_ON_ERROR));

		$detector = $this->createDetector();
		$request = new PluginScaffoldRequest(
			slug: 'custom-css',
			namespace: 'iikiti\\extension\\customcss',
		);

		$conflicts = $detector->detect($request);
		self::assertNotEmpty($conflicts);
		self::assertStringContainsString('composer.json', implode("\n", $conflicts));

		$this->expectException(PluginException::class);
		$detector->assertNoConflicts($request);
	}

	public function testDetectsDiscoveredManifestSlugAndNamespaceCollisions(): void
	{
		$pluginDir = $this->tempDir.'/plugins/existing-plugin';
		mkdir($pluginDir.'/src', 0o755, true);
		file_put_contents($pluginDir.'/plugin.json', json_encode([
			'name' => 'Existing Plugin',
			'slug' => 'existing-plugin',
			'namespace' => 'iikiti\\Extension\\ExistingPlugin',
			'bundle_class' => 'iikiti\\Extension\\ExistingPlugin\\ExistingPluginBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
		], JSON_THROW_ON_ERROR));
		file_put_contents(
			$pluginDir.'/src/ExistingPluginBundle.php',
			<<<'PHP'
				<?php

				declare(strict_types=1);

				namespace iikiti\Extension\ExistingPlugin;

				use iikiti\CMS\Plugin\PluginBundle;

				final class ExistingPluginBundle extends PluginBundle
				{
				}
				PHP
		);

		try {
			$detector = $this->createDetector();

			// Same slug & directory
			$sameSlug = new PluginScaffoldRequest(slug: 'existing-plugin');
			$conflicts = $detector->detect($sameSlug);
			$joined = implode("\n", $conflicts);
			self::assertStringContainsString('Plugin slug "existing-plugin" is already used', $joined);
			self::assertStringContainsString('Namespace "iikiti\\Extension\\ExistingPlugin" is already used', $joined);
			self::assertStringContainsString('Target plugin directory "plugins/existing-plugin" already exists.', $joined);

			// Different slug that produces the same namespace (iikiti-existing-plugin -> ExistingPlugin)
			$sameNamespace = new PluginScaffoldRequest(slug: 'iikiti-existing-plugin');
			$nsConflicts = $detector->detect($sameNamespace);
			self::assertNotEmpty($nsConflicts);
			self::assertStringContainsString('existing-plugin', implode("\n", $nsConflicts));
		} finally {
			\iikiti\CMS\Plugin\PluginAutoloader::unregister('iikiti\\Extension\\ExistingPlugin');
		}
	}

	public function testDetectsExistingTargetPluginDirectoryForDeveloperAndIgnoresBundledTestsDir(): void
	{
		mkdir($this->tempDir.'/cms/extensions/installed/acme-blog', 0o755, true);
		mkdir($this->tempDir.'/tests/Plugin/AcmeBlog', 0o755, true);

		$detector = $this->createDetector();
		$request = new PluginScaffoldRequest(
			slug: 'acme-blog',
			target: PluginScaffoldRequest::TARGET_DEVELOPER,
			vendor: 'Acme',
		);

		$conflicts = $detector->detect($request);
		self::assertCount(1, $conflicts);
		self::assertStringContainsString('cms/extensions/installed/acme-blog', $conflicts[0]);
	}

	public function testDetectsSymlinkAtTargetPluginDirectory(): void
	{
		mkdir($this->tempDir.'/plugins', 0o755, true);
		symlink($this->tempDir.'/nonexistent-target', $this->tempDir.'/plugins/iikiti-broken-link');

		$detector = $this->createDetector();
		$request = new PluginScaffoldRequest(slug: 'iikiti-broken-link');

		$conflicts = $detector->detect($request);
		self::assertCount(1, $conflicts);
		self::assertStringContainsString('plugins/iikiti-broken-link', $conflicts[0]);
	}

	public function testDetectsExistingBundledTestsDirectory(): void
	{
		mkdir($this->tempDir.'/tests/Plugin/Widget', 0o755, true);

		$detector = $this->createDetector();
		$request = new PluginScaffoldRequest(slug: 'iikiti-widget');

		$conflicts = $detector->detect($request);
		self::assertCount(1, $conflicts);
		self::assertStringContainsString('tests/Plugin/Widget', $conflicts[0]);
	}

	private function createDetector(): PluginScaffoldConflictDetector
	{
		$loader = new PluginLoader($this->tempDir, new PluginValidator());

		return new PluginScaffoldConflictDetector($this->tempDir, $loader);
	}

	private function removeDirectory(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}
		$items = scandir($dir);
		if (false === $items) {
			return;
		}
		foreach ($items as $item) {
			if ('.' === $item || '..' === $item) {
				continue;
			}
			$path = $dir.'/'.$item;
			if (is_link($path) || is_file($path)) {
				unlink($path);
			} elseif (is_dir($path)) {
				$this->removeDirectory($path);
			}
		}
		rmdir($dir);
	}
}
