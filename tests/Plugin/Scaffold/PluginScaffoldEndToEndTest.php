<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Scaffold;

use iikiti\CMS\Plugin\PluginAutoloader;
use iikiti\CMS\Plugin\PluginBundle;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Plugin\Scaffold\PluginContractStubCatalog;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldPlanner;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldRequest;
use iikiti\CMS\Plugin\Scaffold\ScaffoldTemplateRenderer;
use iikiti\CMS\Plugin\Scaffold\ScaffoldWriter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class PluginScaffoldEndToEndTest extends TestCase
{
	private string $tempDir;

	/** @var list<string> */
	private array $registeredNamespaces = [];

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-scaffold-e2e-'.bin2hex(random_bytes(6));
		mkdir($this->tempDir.'/plugins', 0755, true);
		mkdir($this->tempDir.'/tests/Plugin', 0755, true);
		mkdir($this->tempDir.'/cms/extensions/installed', 0755, true);

		$repoRoot = dirname(__DIR__, 3);
		symlink($repoRoot.'/vendor', $this->tempDir.'/vendor');
	}

	protected function tearDown(): void
	{
		foreach ($this->registeredNamespaces as $ns) {
			PluginAutoloader::unregister($ns);
		}
		$this->registeredNamespaces = [];
		$this->removeDirectory($this->tempDir);
	}

	public function testBundledPluginWithAllStubsAndAllUiDiscoversInstantiatesAndPassesAllGeneratedTests(): void
	{
		$this->registeredNamespaces[] = 'iikiti\\Extension\\E2eFull';

		$request = new PluginScaffoldRequest(
			slug: 'iikiti-e2e-full',
			target: PluginScaffoldRequest::TARGET_BUNDLED,
			description: 'End-to-end smoke test plugin with all stubs',
			ui: ['editor', 'admin', 'site'],
			with: PluginContractStubCatalog::knownKeys(),
		);

		$planner = new PluginScaffoldPlanner(new PluginContractStubCatalog(), new ScaffoldTemplateRenderer());
		$plan = $planner->plan($request);

		$writer = new ScaffoldWriter($this->tempDir);
		$writer->write($plan);

		// Verify PluginLoader::discoverBundled() discovers and instantiates the bundle
		$loader = new PluginLoader($this->tempDir, new PluginValidator());
		$discovered = $loader->discoverBundled();
		self::assertCount(1, $discovered);
		self::assertSame('iikiti-e2e-full', $discovered[0]['manifest']->slug);

		$bundle = $loader->instantiate($discovered[0]);
		self::assertInstanceOf(PluginBundle::class, $bundle);
		self::assertSame('iikiti-e2e-full', $bundle->getPluginSlug());

		// Execute all 12 generated PHPUnit tests (BundleTest + all 11 stub tests) in a subprocess
		$bootstrapPath = $this->tempDir.'/e2e-bundled-bootstrap.php';
		$bootstrapCode = sprintf(
			"<?php\nrequire_once %s;\n\\iikiti\\CMS\\Plugin\\PluginAutoloader::register(%s, %s);\n\\iikiti\\CMS\\Plugin\\PluginAutoloader::register(%s, %s);\n",
			var_export($this->tempDir.'/vendor/autoload.php', true),
			var_export($request->namespace, true),
			var_export($this->tempDir.'/plugins/iikiti-e2e-full/src', true),
			var_export('iikiti\\CMS\\Tests\\Plugin\\E2eFull', true),
			var_export($this->tempDir.'/tests/Plugin/E2eFull', true),
		);
		file_put_contents($bootstrapPath, $bootstrapCode);

		$repoRoot = dirname(__DIR__, 3);
		$process = new Process([
			PHP_BINARY,
			$repoRoot.'/vendor/bin/phpunit',
			'--no-configuration',
			'--bootstrap',
			$bootstrapPath,
			$this->tempDir.'/tests/Plugin/E2eFull',
		], $this->tempDir);
		$process->run();

		self::assertSame(
			0,
			$process->getExitCode(),
			sprintf("Generated bundled plugin tests failed:\nSTDOUT:\n%s\nSTDERR:\n%s", $process->getOutput(), $process->getErrorOutput()),
		);
		self::assertStringContainsString('OK (12 tests', $process->getOutput());
	}

	public function testDeveloperPluginValidatesAndPassesOwnPhpunitConfiguration(): void
	{
		$this->registeredNamespaces[] = 'Acme\\AcmeE2eDev';

		$request = new PluginScaffoldRequest(
			slug: 'acme-e2e-dev',
			target: PluginScaffoldRequest::TARGET_DEVELOPER,
			vendor: 'Acme',
			description: 'End-to-end developer plugin',
			ui: ['editor', 'admin', 'site'],
			with: ['csp', 'audit-actions', 'api-controller', 'dbobject'],
		);

		$planner = new PluginScaffoldPlanner(new PluginContractStubCatalog(), new ScaffoldTemplateRenderer());
		$plan = $planner->plan($request);

		$writer = new ScaffoldWriter($this->tempDir);
		$writer->write($plan);

		$pluginDir = $this->tempDir.'/cms/extensions/installed/acme-e2e-dev';
		self::assertFileDoesNotExist($pluginDir.'/'.PluginLoader::INSTALL_INFO_FILE);

		$manifest = PluginManifest::fromFile($pluginDir.'/'.PluginManifest::FILENAME);
		$validator = new PluginValidator();
		$validator->validateManifest($manifest, false);
		PluginAutoloader::registerPlugin($manifest, $pluginDir);
		$validator->validateBundleClass($manifest, $pluginDir);

		// Execute the developer plugin's own phpunit.xml.dist
		$repoRoot = dirname(__DIR__, 3);
		$process = new Process([
			PHP_BINARY,
			$repoRoot.'/vendor/bin/phpunit',
			'-c',
			$pluginDir.'/phpunit.xml.dist',
		], $this->tempDir);
		$process->run();

		self::assertSame(
			0,
			$process->getExitCode(),
			sprintf("Generated developer plugin tests failed:\nSTDOUT:\n%s\nSTDERR:\n%s", $process->getOutput(), $process->getErrorOutput()),
		);
		// BundleTest + 4 explicit stubs + 2 implied stubs (admin, page-render) = 7 tests
		self::assertStringContainsString('OK (7 tests', $process->getOutput());
	}

	public function testBundledPluginNoUiBranchesForPageRenderAndAdminPassGeneratedTests(): void
	{
		$this->registeredNamespaces[] = 'iikiti\\Extension\\E2eNoUi';

		$request = new PluginScaffoldRequest(
			slug: 'iikiti-e2e-no-ui',
			target: PluginScaffoldRequest::TARGET_BUNDLED,
			ui: [],
			with: ['page-render', 'admin'],
		);

		$planner = new PluginScaffoldPlanner(new PluginContractStubCatalog(), new ScaffoldTemplateRenderer());
		$plan = $planner->plan($request);

		$writer = new ScaffoldWriter($this->tempDir);
		$writer->write($plan);

		$bootstrapPath = $this->tempDir.'/e2e-no-ui-bootstrap.php';
		$bootstrapCode = sprintf(
			"<?php\nrequire_once %s;\n\\iikiti\\CMS\\Plugin\\PluginAutoloader::register(%s, %s);\n\\iikiti\\CMS\\Plugin\\PluginAutoloader::register(%s, %s);\n",
			var_export($this->tempDir.'/vendor/autoload.php', true),
			var_export($request->namespace, true),
			var_export($this->tempDir.'/plugins/iikiti-e2e-no-ui/src', true),
			var_export('iikiti\\CMS\\Tests\\Plugin\\E2eNoUi', true),
			var_export($this->tempDir.'/tests/Plugin/E2eNoUi', true),
		);
		file_put_contents($bootstrapPath, $bootstrapCode);

		$repoRoot = dirname(__DIR__, 3);
		$process = new Process([
			PHP_BINARY,
			$repoRoot.'/vendor/bin/phpunit',
			'--no-configuration',
			'--bootstrap',
			$bootstrapPath,
			$this->tempDir.'/tests/Plugin/E2eNoUi',
		], $this->tempDir);
		$process->run();

		self::assertSame(
			0,
			$process->getExitCode(),
			sprintf("Generated no-UI plugin tests failed:\nSTDOUT:\n%s\nSTDERR:\n%s", $process->getOutput(), $process->getErrorOutput()),
		);
		self::assertStringContainsString('OK (3 tests', $process->getOutput());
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
