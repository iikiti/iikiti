<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Command\Plugin;

use iikiti\CMS\Command\Plugin\MakeCommand;
use iikiti\CMS\Plugin\Exception\InvalidManifestException;
use iikiti\CMS\Plugin\PluginAutoloader;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Plugin\Scaffold\PluginContractStubCatalog;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldConflictDetector;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldPlanner;
use iikiti\CMS\Plugin\Scaffold\RootWiringUpdater;
use iikiti\CMS\Plugin\Scaffold\ScaffoldTemplateRenderer;
use iikiti\CMS\Plugin\Scaffold\ScaffoldWriter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MakeCommandTest extends TestCase
{
	private string $tempDir;

	/** @var list<string> */
	private array $registeredNamespaces = [];

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-make-cmd-'.bin2hex(random_bytes(6));
		mkdir($this->tempDir.'/plugins', 0o755, true);
		mkdir($this->tempDir.'/tests/Plugin', 0o755, true);
		mkdir($this->tempDir.'/cms/extensions/installed', 0o755, true);
		mkdir($this->tempDir.'/cms/extensions/active', 0o755, true);
		mkdir($this->tempDir.'/assets/build', 0o755, true);

		file_put_contents(
			$this->tempDir.'/composer.json',
			<<<'JSON'
				{
				    "autoload": {
				        "psr-4": {
				            "iikiti\\CMS\\": "src/",
				            "iikiti\\Extension\\CustomCss\\": "plugins/iikiti-custom-css/src/"
				        }
				    }
				}

				JSON
		);

		file_put_contents(
			$this->tempDir.'/phpstan.neon',
			<<<'NEON'
				parameters:
					level: 8
					paths:
						- src
						- plugins/iikiti-custom-css/src
						- tests

				NEON
		);

		file_put_contents(
			$this->tempDir.'/assets/build/esm-entries.json',
			<<<'JSON'
				[
					{
						"entry": "./plugins/iikiti-custom-css/assets/editor/index.js",
						"outputPath": "plugins/iikiti-custom-css/public/dist",
						"filename": "editor.js"
					}
				]

				JSON
		);
	}

	protected function tearDown(): void
	{
		foreach ($this->registeredNamespaces as $ns) {
			PluginAutoloader::unregister($ns);
		}
		$this->registeredNamespaces = [];
		$this->removeDirectory($this->tempDir);
	}

	private function createCommand(?PluginValidator $validator = null): MakeCommand
	{
		$resolvedValidator = $validator ?? new PluginValidator();
		$loader = new PluginLoader($this->tempDir, $resolvedValidator);

		return new MakeCommand(
			$this->tempDir,
			new PluginScaffoldConflictDetector($this->tempDir, $loader),
			new PluginScaffoldPlanner(new PluginContractStubCatalog(), new ScaffoldTemplateRenderer()),
			new ScaffoldWriter($this->tempDir),
			new RootWiringUpdater($this->tempDir),
			$resolvedValidator,
		);
	}

	public function testNonInteractiveBundledRunScaffoldsWiresAndVerifies(): void
	{
		$this->registeredNamespaces[] = 'iikiti\\Extension\\CmdAlpha';
		$tester = new CommandTester($this->createCommand());

		$exitCode = $tester->execute([
			'slug' => 'iikiti-cmd-alpha',
			'--ui' => ['editor,admin'],
			'--with' => ['csp'],
			'--description' => 'Alpha test plugin',
		], ['interactive' => false]);

		self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
		$display = (string) preg_replace('/\s+/', ' ', (string) preg_replace('/\r?\n\s*!\s*/', ' ', $tester->getDisplay()));
		self::assertStringContainsString('implied contract stub', $display);
		self::assertStringContainsString('admin', $display);
		self::assertStringContainsString('composer dump-autoload', $display);
		self::assertStringContainsString('bun run build', $display);
		self::assertStringContainsString('scaffolded and verified', $display);

		self::assertFileExists($this->tempDir.'/plugins/iikiti-cmd-alpha/plugin.json');
		self::assertFileExists($this->tempDir.'/plugins/iikiti-cmd-alpha/src/CmdAlphaBundle.php');
		self::assertFileExists($this->tempDir.'/plugins/iikiti-cmd-alpha/src/Admin/CmdAlphaAdminExtension.php');
		self::assertFileExists($this->tempDir.'/plugins/iikiti-cmd-alpha/src/Security/CmdAlphaCspDirectiveContributor.php');
		self::assertFileExists($this->tempDir.'/tests/Plugin/CmdAlpha/CmdAlphaBundleTest.php');

		// Root wiring files were updated
		self::assertStringContainsString('CmdAlpha', (string) file_get_contents($this->tempDir.'/composer.json'));
		self::assertStringContainsString('plugins/iikiti-cmd-alpha/src', (string) file_get_contents($this->tempDir.'/phpstan.neon'));
		self::assertStringContainsString('iikiti-cmd-alpha/assets/admin/index.js', (string) file_get_contents($this->tempDir.'/assets/build/esm-entries.json'));
	}

	public function testBundledRunWithNoWirePrintsManualStepsWithoutEditingRootFiles(): void
	{
		$this->registeredNamespaces[] = 'iikiti\\Extension\\CmdNoWire';
		$composerBefore = (string) file_get_contents($this->tempDir.'/composer.json');
		$phpstanBefore = (string) file_get_contents($this->tempDir.'/phpstan.neon');

		$tester = new CommandTester($this->createCommand());
		$exitCode = $tester->execute([
			'slug' => 'iikiti-cmd-no-wire',
			'--no-wire' => true,
		], ['interactive' => false]);

		self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
		self::assertStringContainsString('Manual wiring steps', $tester->getDisplay());
		self::assertSame($composerBefore, file_get_contents($this->tempDir.'/composer.json'));
		self::assertSame($phpstanBefore, file_get_contents($this->tempDir.'/phpstan.neon'));
	}

	public function testDryRunWritesNothingAndListsPlannedFiles(): void
	{
		$composerBefore = (string) file_get_contents($this->tempDir.'/composer.json');
		$tester = new CommandTester($this->createCommand());

		$exitCode = $tester->execute([
			'slug' => 'iikiti-cmd-dry',
			'--dry-run' => true,
		], ['interactive' => false]);

		self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
		$display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
		self::assertStringContainsString('No files were written', $display);
		self::assertStringContainsString('plugins/iikiti-cmd-dry/plugin.json', $display);
		self::assertDirectoryDoesNotExist($this->tempDir.'/plugins/iikiti-cmd-dry');
		self::assertDirectoryDoesNotExist($this->tempDir.'/tests/Plugin/CmdDry');
		self::assertSame($composerBefore, file_get_contents($this->tempDir.'/composer.json'));
	}

	public function testDeveloperRunWithEnablePrintsInstructionsAndCreatesNoSymlinkOrInstallInfo(): void
	{
		$this->registeredNamespaces[] = 'Acme\\AcmeDevOne';
		$tester = new CommandTester($this->createCommand());

		$exitCode = $tester->execute([
			'slug' => 'acme-dev-one',
			'--target' => 'developer',
			'--vendor' => 'Acme',
			'--enable' => true,
		], ['interactive' => false]);

		self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
		$display = $tester->getDisplay();
		self::assertStringContainsString('PLUGIN_ALLOW_NON_APPROVED=true', $display);
		self::assertStringContainsString('iikiti:plugin:enable acme-dev-one', $display);
		self::assertStringContainsString('cache:clear', $display);
		self::assertStringContainsString('INTERNAL_API_TOKEN', $display);

		$pluginDir = $this->tempDir.'/cms/extensions/installed/acme-dev-one';
		self::assertFileExists($pluginDir.'/plugin.json');
		self::assertFileExists($pluginDir.'/composer.json');
		self::assertFileExists($pluginDir.'/README.md');
		self::assertFileExists($pluginDir.'/phpunit.xml.dist');
		self::assertFileExists($pluginDir.'/tests/bootstrap.php');
		self::assertFileDoesNotExist($pluginDir.'/'.PluginLoader::INSTALL_INFO_FILE);
		self::assertFalse(is_link($this->tempDir.'/cms/extensions/active/acme-dev-one'));
	}

	public function testDeveloperRunRejectsReservedIikitiVendor(): void
	{
		$tester = new CommandTester($this->createCommand());

		$exitCode = $tester->execute([
			'slug' => 'acme-bad-vendor',
			'--target' => 'developer',
			'--vendor' => 'IiKiTi',
		], ['interactive' => false]);

		self::assertSame(Command::FAILURE, $exitCode);
		self::assertStringContainsString('reserved', strtolower($tester->getDisplay()));
		self::assertDirectoryDoesNotExist($this->tempDir.'/cms/extensions/installed/acme-bad-vendor');
	}

	public function testInteractiveRunPromptsForMissingInputs(): void
	{
		$this->registeredNamespaces[] = 'Beta\\BetaInteractive';
		$tester = new CommandTester($this->createCommand());
		$tester->setInputs([
			'beta-interactive', // slug
			'developer',        // target
			'Beta',             // vendor
			'Beta Interactive', // name
			'Interactive demo', // description
			'beta.interactive', // primary-category
			'demo.interactive', // secondary-categories
			'opt_in',           // activation-mode
			'site',             // scope
			'',                 // ui
			'flow',             // with
		]);

		$exitCode = $tester->execute([], ['interactive' => true]);

		self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
		self::assertFileExists($this->tempDir.'/cms/extensions/installed/beta-interactive/src/Workflow/BetaInteractiveFlowProvider.php');
		self::assertFileExists($this->tempDir.'/cms/extensions/installed/beta-interactive/tests/BetaInteractiveFlowProviderTest.php');
	}

	public function testFailsCleanlyInNonInteractiveModeWhenSlugMissing(): void
	{
		$tester = new CommandTester($this->createCommand());

		$exitCode = $tester->execute([], ['interactive' => false]);

		self::assertSame(Command::FAILURE, $exitCode);
		self::assertStringContainsString('slug', strtolower($tester->getDisplay()));
	}

	public function testFailsOnCollisionBeforeWriting(): void
	{
		mkdir($this->tempDir.'/plugins/iikiti-collision', 0o755, true);
		$tester = new CommandTester($this->createCommand());

		$exitCode = $tester->execute([
			'slug' => 'iikiti-collision',
		], ['interactive' => false]);

		self::assertSame(Command::FAILURE, $exitCode);
		self::assertStringContainsString('conflicts', strtolower($tester->getDisplay()));
	}

	public function testPostWriteVerificationFailureReportsWrittenPathsWithoutDeletingThem(): void
	{
		$this->registeredNamespaces[] = 'iikiti\\Extension\\VerifyFail';

		$failingValidator = new class extends PluginValidator {
			#[\Override]
			public function validateBundleClass(PluginManifest $manifest, string $pluginPath): void
			{
				throw new InvalidManifestException('Simulated post-write bundle verification failure.');
			}
		};

		$tester = new CommandTester($this->createCommand($failingValidator));
		$exitCode = $tester->execute([
			'slug' => 'iikiti-verify-fail',
			'--no-wire' => true,
		], ['interactive' => false]);

		self::assertSame(Command::FAILURE, $exitCode);
		$display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
		self::assertStringContainsString('Post-write verification failed', $display);
		self::assertStringContainsString('Simulated post-write bundle verification failure.', $display);
		self::assertStringContainsString('plugins/iikiti-verify-fail/plugin.json', $display);

		// Files must NOT be silently deleted so the developer can inspect them
		self::assertFileExists($this->tempDir.'/plugins/iikiti-verify-fail/plugin.json');
	}

	public function testCommandIsRestrictedToDevAndTestEnvironments(): void
	{
		$reflection = new \ReflectionClass(MakeCommand::class);
		$whenAttrs = $reflection->getAttributes(\Symfony\Component\DependencyInjection\Attribute\When::class);
		$envs = array_map(
			static fn (\ReflectionAttribute $attr): string => $attr->newInstance()->env,
			$whenAttrs,
		);
		sort($envs);

		self::assertSame(['dev', 'test'], $envs);
	}

	public function testSupportsRepeatableUiAndWithOptionsAndOmitsBunRunBuildWithoutUi(): void
	{
		$this->registeredNamespaces[] = 'iikiti\\Extension\\RepeatableOpts';
		$this->registeredNamespaces[] = 'iikiti\\Extension\\NoUiNext';

		$tester = new CommandTester($this->createCommand());
		$exitCode = $tester->execute([
			'slug' => 'iikiti-repeatable-opts',
			'--ui' => ['editor', 'site'],
			'--with' => ['csp', 'flow'],
			'--no-wire' => true,
		], ['interactive' => false]);

		self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
		self::assertFileExists($this->tempDir.'/plugins/iikiti-repeatable-opts/assets/editor/index.js');
		self::assertFileExists($this->tempDir.'/plugins/iikiti-repeatable-opts/assets/site/index.js');
		self::assertFileExists($this->tempDir.'/plugins/iikiti-repeatable-opts/src/Security/RepeatableOptsCspDirectiveContributor.php');
		self::assertFileExists($this->tempDir.'/plugins/iikiti-repeatable-opts/src/Workflow/RepeatableOptsFlowProvider.php');

		$noUiTester = new CommandTester($this->createCommand());
		$noUiExit = $noUiTester->execute([
			'slug' => 'iikiti-no-ui-next',
			'--no-wire' => true,
		], ['interactive' => false]);

		self::assertSame(Command::SUCCESS, $noUiExit, $noUiTester->getDisplay());
		self::assertStringContainsString('composer dump-autoload', $noUiTester->getDisplay());
		self::assertStringNotContainsString('bun run build', $noUiTester->getDisplay());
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
