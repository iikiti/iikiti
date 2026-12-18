<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Scaffold;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\Scaffold\PluginContractStubCatalog;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldPlan;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldPlanner;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldRequest;
use iikiti\CMS\Plugin\Scaffold\ScaffoldFile;
use iikiti\CMS\Plugin\Scaffold\ScaffoldTemplateRenderer;
use iikiti\CMS\Plugin\Scaffold\ScaffoldWriter;
use PHPUnit\Framework\TestCase;

final class ScaffoldWriterTest extends TestCase
{
	private string $tempDir;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-scaffold-writer-'.bin2hex(random_bytes(6));
		mkdir($this->tempDir.'/plugins', 0o755, true);
		mkdir($this->tempDir.'/tests/Plugin', 0o755, true);
		mkdir($this->tempDir.'/cms/extensions/installed', 0o755, true);
	}

	protected function tearDown(): void
	{
		$this->removeDirectory($this->tempDir);
	}

	private function planner(): PluginScaffoldPlanner
	{
		return new PluginScaffoldPlanner(
			new PluginContractStubCatalog(),
			new ScaffoldTemplateRenderer(),
		);
	}

	public function testWritesBundledPluginAtomicallyWithExpectedPermissionsAndCleansStaging(): void
	{
		$request = new PluginScaffoldRequest(slug: 'iikiti-demo-box');
		$plan = $this->planner()->plan($request);
		$writer = new ScaffoldWriter($this->tempDir);

		$written = $writer->write($plan);

		self::assertContains('plugins/iikiti-demo-box/plugin.json', $written);
		self::assertContains('plugins/iikiti-demo-box/src/DemoBoxBundle.php', $written);
		self::assertContains('tests/Plugin/DemoBox/DemoBoxBundleTest.php', $written);

		$manifestPath = $this->tempDir.'/plugins/iikiti-demo-box/plugin.json';
		self::assertFileExists($manifestPath);
		self::assertSame(0o644, fileperms($manifestPath) & 0o777);
		self::assertSame(0o755, fileperms($this->tempDir.'/plugins/iikiti-demo-box') & 0o777);

		// Staging run directory must be cleaned up
		$stagingRoot = $this->tempDir.'/var/scaffold';
		if (is_dir($stagingRoot)) {
			$entries = scandir($stagingRoot);
			$remaining = false === $entries ? [] : array_diff($entries, ['.', '..']);
			self::assertSame([], array_values($remaining));
		}
	}

	public function testDryRunWritesNothingAndReturnsPlannedPaths(): void
	{
		$request = new PluginScaffoldRequest(slug: 'iikiti-dry-run', dryRun: true);
		$plan = $this->planner()->plan($request);
		$writer = new ScaffoldWriter($this->tempDir);

		$paths = $writer->write($plan);

		self::assertContains('plugins/iikiti-dry-run/plugin.json', $paths);
		self::assertDirectoryDoesNotExist($this->tempDir.'/plugins/iikiti-dry-run');
		self::assertDirectoryDoesNotExist($this->tempDir.'/tests/Plugin/DryRun');
		self::assertDirectoryDoesNotExist($this->tempDir.'/var/scaffold');
	}

	public function testRefusesExistingTargetDirectory(): void
	{
		mkdir($this->tempDir.'/plugins/iikiti-existing', 0o755, true);

		$request = new PluginScaffoldRequest(slug: 'iikiti-existing');
		$plan = $this->planner()->plan($request);
		$writer = new ScaffoldWriter($this->tempDir);

		$this->expectException(PluginException::class);
		$this->expectExceptionMessage('already exists');
		$writer->write($plan);
	}

	public function testRefusesPathTraversalInScaffoldFile(): void
	{
		$request = new PluginScaffoldRequest(slug: 'iikiti-escape');
		$manifest = PluginManifest::fromArray([
			'name' => 'Escape',
			'slug' => 'iikiti-escape',
			'namespace' => 'iikiti\\Extension\\Escape',
			'bundle_class' => 'iikiti\\Extension\\Escape\\EscapeBundle',
			'version' => '0.1.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
		]);

		$maliciousPlan = new PluginScaffoldPlan(
			request: $request,
			manifest: $manifest,
			pluginRelativeDir: 'plugins/iikiti-escape',
			testsRelativeDir: null,
			effectiveWith: [],
			impliedStubs: [],
			files: [
				new ScaffoldFile('../../evil.php', '<?php', ScaffoldFile::TREE_PLUGIN),
			],
		);

		$writer = new ScaffoldWriter($this->tempDir);

		$this->expectException(PluginException::class);
		$writer->write($maliciousPlan);
	}

	public function testRefusesEscapingPluginRoot(): void
	{
		$request = new PluginScaffoldRequest(slug: 'iikiti-escape-root');
		$manifest = PluginManifest::fromArray([
			'name' => 'Escape Root',
			'slug' => 'iikiti-escape-root',
			'namespace' => 'iikiti\\Extension\\EscapeRoot',
			'bundle_class' => 'iikiti\\Extension\\EscapeRoot\\EscapeRootBundle',
			'version' => '0.1.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
		]);

		$maliciousPlan = new PluginScaffoldPlan(
			request: $request,
			manifest: $manifest,
			pluginRelativeDir: 'src/EvilPlugin',
			testsRelativeDir: null,
			effectiveWith: [],
			impliedStubs: [],
			files: [
				new ScaffoldFile('plugin.json', '{}', ScaffoldFile::TREE_PLUGIN),
			],
		);

		$writer = new ScaffoldWriter($this->tempDir);

		$this->expectException(PluginException::class);
		$writer->write($maliciousPlan);
	}

	public function testRefusesSymlinkAlongTargetPath(): void
	{
		$outsideDir = sys_get_temp_dir().'/iikiti-scaffold-outside-'.bin2hex(random_bytes(4));
		mkdir($outsideDir, 0o755, true);

		try {
			rmdir($this->tempDir.'/plugins');
			symlink($outsideDir, $this->tempDir.'/plugins');

			$request = new PluginScaffoldRequest(slug: 'iikiti-symlink-test');
			$plan = $this->planner()->plan($request);
			$writer = new ScaffoldWriter($this->tempDir);

			$this->expectException(PluginException::class);
			$this->expectExceptionMessage('symlink');
			$writer->write($plan);
		} finally {
			if (is_link($this->tempDir.'/plugins')) {
				unlink($this->tempDir.'/plugins');
			}
			$this->removeDirectory($outsideDir);
		}
	}

	public function testRollsBackFirstTreeWhenSecondTreeRenameFails(): void
	{
		$request = new PluginScaffoldRequest(slug: 'iikiti-rollback-test');
		$plan = $this->planner()->plan($request);

		$renameCalls = 0;
		$writer = new ScaffoldWriter(
			$this->tempDir,
			static function (string $from, string $to) use (&$renameCalls): bool {
				++$renameCalls;
				if (2 === $renameCalls) {
					return false;
				}

				return rename($from, $to);
			},
		);

		try {
			$writer->write($plan);
			self::fail('Expected PluginException when second tree rename fails.');
		} catch (PluginException $exception) {
			self::assertStringContainsString('rolled back', strtolower($exception->getMessage()));
		}

		// Both plugin dir and tests dir must be absent after rollback, and var/scaffold must be empty
		self::assertDirectoryDoesNotExist($this->tempDir.'/plugins/iikiti-rollback-test');
		self::assertDirectoryDoesNotExist($this->tempDir.'/tests/Plugin/RollbackTest');
		$stagingRoot = $this->tempDir.'/var/scaffold';
		if (is_dir($stagingRoot)) {
			$entries = scandir($stagingRoot);
			$remaining = false === $entries ? [] : array_diff($entries, ['.', '..']);
			self::assertSame([], array_values($remaining));
		}
	}

	public function testRefusesExistingTestsDirectoryWithoutWritingPlugin(): void
	{
		mkdir($this->tempDir.'/tests/Plugin/ExistingTests', 0o755, true);

		$request = new PluginScaffoldRequest(slug: 'iikiti-existing-tests');
		$plan = $this->planner()->plan($request);
		$writer = new ScaffoldWriter($this->tempDir);

		try {
			$writer->write($plan);
			self::fail('Expected PluginException for existing tests directory.');
		} catch (PluginException $exception) {
			self::assertStringContainsString('already exists', $exception->getMessage());
		}

		self::assertDirectoryDoesNotExist($this->tempDir.'/plugins/iikiti-existing-tests');
	}

	public function testRefusesSymlinkAtVarScaffold(): void
	{
		$outsideDir = sys_get_temp_dir().'/iikiti-scaffold-var-'.bin2hex(random_bytes(4));
		mkdir($outsideDir, 0o755, true);
		mkdir($this->tempDir.'/var', 0o755, true);
		symlink($outsideDir, $this->tempDir.'/var/scaffold');

		try {
			$request = new PluginScaffoldRequest(slug: 'iikiti-var-link');
			$plan = $this->planner()->plan($request);
			$writer = new ScaffoldWriter($this->tempDir);

			$this->expectException(PluginException::class);
			$this->expectExceptionMessage('symlink');
			$writer->write($plan);
		} finally {
			if (is_link($this->tempDir.'/var/scaffold')) {
				unlink($this->tempDir.'/var/scaffold');
			}
			$this->removeDirectory($outsideDir);
		}
	}

	public function testWritesDeveloperPluginWithNullTestsRelativeDir(): void
	{
		$request = new PluginScaffoldRequest(
			slug: 'acme-writer-dev',
			target: PluginScaffoldRequest::TARGET_DEVELOPER,
			vendor: 'Acme',
		);
		$plan = $this->planner()->plan($request);
		self::assertNull($plan->testsRelativeDir);

		$writer = new ScaffoldWriter($this->tempDir);
		$written = $writer->write($plan);

		self::assertContains('cms/extensions/installed/acme-writer-dev/plugin.json', $written);
		self::assertContains('cms/extensions/installed/acme-writer-dev/tests/AcmeWriterDevBundleTest.php', $written);
		self::assertFileExists($this->tempDir.'/cms/extensions/installed/acme-writer-dev/plugin.json');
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
