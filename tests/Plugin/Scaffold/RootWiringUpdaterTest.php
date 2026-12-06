<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Scaffold;

use iikiti\CMS\Plugin\Scaffold\PluginScaffoldRequest;
use iikiti\CMS\Plugin\Scaffold\RootWiringUpdater;
use PHPUnit\Framework\TestCase;

final class RootWiringUpdaterTest extends TestCase
{
	private string $tempDir;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-scaffold-wiring-'.bin2hex(random_bytes(6));
		mkdir($this->tempDir.'/assets/build', 0o755, true);
	}

	protected function tearDown(): void
	{
		$this->removeDirectory($this->tempDir);
	}

	private function writeFixtures(): void
	{
		// Deliberately mixes spaces and tabs (like the real root composer.json)
		file_put_contents(
			$this->tempDir.'/composer.json',
			<<<'JSON'
				{
				    "autoload": {
				        "psr-4": {
				            "iikiti\\CMS\\": "src/",
				            "iikiti\\Extension\\CustomCss\\": "plugins/iikiti-custom-css/src/",
				            "iikiti\\Extension\\SemanticSearch\\": "plugins/iikiti-semantic-search/src/"
				        },
						"classmap": ["config/"]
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
						- plugins/iikiti-semantic-search/src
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

	public function testUpdatesAllThreeRootFilesPreservesMixedFormattingAndIsIdempotent(): void
	{
		$this->writeFixtures();

		$updater = new RootWiringUpdater($this->tempDir);
		$request = new PluginScaffoldRequest(
			slug: 'iikiti-demo-box',
			ui: ['editor', 'admin'],
		);

		$result = $updater->update($request);

		self::assertSame(['composer.json', 'phpstan.neon', 'assets/build/esm-entries.json'], $result->updatedFiles);
		self::assertSame([], $result->skippedFiles);
		self::assertSame([], $result->manualSteps);

		// composer.json: valid JSON, new entry present, unrelated tab-indented line preserved verbatim
		$composerRaw = (string) file_get_contents($this->tempDir.'/composer.json');
		self::assertStringContainsString("\t\t\"classmap\": [\"config/\"]", $composerRaw);
		$composerDecoded = json_decode($composerRaw, true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($composerDecoded);
		self::assertSame(
			'plugins/iikiti-demo-box/src/',
			$composerDecoded['autoload']['psr-4']['iikiti\\Extension\\DemoBox\\'],
		);

		// phpstan.neon: new path inserted with tab indentation after last plugins/*/src line
		$phpstanRaw = (string) file_get_contents($this->tempDir.'/phpstan.neon');
		self::assertStringContainsString(
			"\t\t- plugins/iikiti-semantic-search/src\n\t\t- plugins/iikiti-demo-box/src\n\t\t- tests",
			$phpstanRaw,
		);

		// esm-entries.json: valid JSON with both UI entries appended
		$esmRaw = (string) file_get_contents($this->tempDir.'/assets/build/esm-entries.json');
		$esmDecoded = json_decode($esmRaw, true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($esmDecoded);
		self::assertCount(3, $esmDecoded);
		self::assertSame('./plugins/iikiti-demo-box/assets/editor/index.js', $esmDecoded[1]['entry']);
		self::assertSame('editor.js', $esmDecoded[1]['filename']);
		self::assertSame('./plugins/iikiti-demo-box/assets/admin/index.js', $esmDecoded[2]['entry']);
		self::assertSame('admin.js', $esmDecoded[2]['filename']);

		// Second run is a pure no-op (idempotent)
		$secondResult = $updater->update($request);
		self::assertSame([], $secondResult->updatedFiles);
		self::assertSame(['composer.json', 'phpstan.neon', 'assets/build/esm-entries.json'], $secondResult->skippedFiles);
		self::assertSame([], $secondResult->manualSteps);
		self::assertSame($composerRaw, file_get_contents($this->tempDir.'/composer.json'));
		self::assertSame($phpstanRaw, file_get_contents($this->tempDir.'/phpstan.neon'));
		self::assertSame($esmRaw, file_get_contents($this->tempDir.'/assets/build/esm-entries.json'));
	}

	public function testFallsBackGracefullyWithManualStepsWhenAnchorsAreMissing(): void
	{
		$composerOriginal = "{\n    \"autoload\": {\"psr-4\": {\"iikiti\\\\CMS\\\\\": \"src/\"}}\n}\n";
		$phpstanOriginal = "parameters:\n\tlevel: 8\n\tpaths:\n\t\t- src\n";
		$esmOriginal = 'not valid json';

		file_put_contents($this->tempDir.'/composer.json', $composerOriginal);
		file_put_contents($this->tempDir.'/phpstan.neon', $phpstanOriginal);
		file_put_contents($this->tempDir.'/assets/build/esm-entries.json', $esmOriginal);

		$updater = new RootWiringUpdater($this->tempDir);
		$request = new PluginScaffoldRequest(slug: 'iikiti-demo-box', ui: ['editor']);

		$result = $updater->update($request);

		self::assertSame([], $result->updatedFiles);
		self::assertCount(3, $result->manualSteps);

		// Files must remain completely untouched
		self::assertSame($composerOriginal, file_get_contents($this->tempDir.'/composer.json'));
		self::assertSame($phpstanOriginal, file_get_contents($this->tempDir.'/phpstan.neon'));
		self::assertSame($esmOriginal, file_get_contents($this->tempDir.'/assets/build/esm-entries.json'));
	}

	public function testDryRunAndNoWireLeaveFilesUntouched(): void
	{
		$this->writeFixtures();
		$composerBefore = (string) file_get_contents($this->tempDir.'/composer.json');
		$phpstanBefore = (string) file_get_contents($this->tempDir.'/phpstan.neon');
		$esmBefore = (string) file_get_contents($this->tempDir.'/assets/build/esm-entries.json');

		$updater = new RootWiringUpdater($this->tempDir);

		$dryRunResult = $updater->update(new PluginScaffoldRequest(slug: 'iikiti-dry', ui: ['editor'], dryRun: true));
		self::assertSame(['composer.json', 'phpstan.neon', 'assets/build/esm-entries.json'], $dryRunResult->updatedFiles);
		self::assertSame($composerBefore, file_get_contents($this->tempDir.'/composer.json'));
		self::assertSame($phpstanBefore, file_get_contents($this->tempDir.'/phpstan.neon'));
		self::assertSame($esmBefore, file_get_contents($this->tempDir.'/assets/build/esm-entries.json'));

		$noWireResult = $updater->update(new PluginScaffoldRequest(slug: 'iikiti-nowire', ui: ['editor'], noWire: true));
		self::assertSame([], $noWireResult->updatedFiles);
		self::assertCount(3, $noWireResult->manualSteps);
		self::assertSame($composerBefore, file_get_contents($this->tempDir.'/composer.json'));
	}

	public function testHandlesMidListComposerAnchorWithTrailingCommaAndEmptyEsmEntries(): void
	{
		file_put_contents(
			$this->tempDir.'/composer.json',
			<<<'JSON'
				{
				    "autoload": {
				        "psr-4": {
				            "iikiti\\Extension\\CustomCss\\": "plugins/iikiti-custom-css/src/",
				            "iikiti\\CMS\\": "src/"
				        }
				    }
				}

				JSON
		);
		file_put_contents($this->tempDir.'/phpstan.neon', "parameters:\n\tpaths:\n\t\t- plugins/iikiti-custom-css/src\n");
		file_put_contents($this->tempDir.'/assets/build/esm-entries.json', "[]\n");

		$updater = new RootWiringUpdater($this->tempDir);
		$request = new PluginScaffoldRequest(slug: 'iikiti-mid', ui: ['editor']);
		$result = $updater->update($request);

		self::assertSame(['composer.json', 'phpstan.neon', 'assets/build/esm-entries.json'], $result->updatedFiles);
		$composerDecoded = json_decode((string) file_get_contents($this->tempDir.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($composerDecoded);
		self::assertSame('plugins/iikiti-mid/src/', $composerDecoded['autoload']['psr-4']['iikiti\\Extension\\Mid\\']);
		self::assertSame('src/', $composerDecoded['autoload']['psr-4']['iikiti\\CMS\\']);

		$esmDecoded = json_decode((string) file_get_contents($this->tempDir.'/assets/build/esm-entries.json'), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($esmDecoded);
		self::assertCount(1, $esmDecoded);
		self::assertSame('./plugins/iikiti-mid/assets/editor/index.js', $esmDecoded[0]['entry']);

		// Partial UI idempotency: adding admin when editor already exists appends only admin
		$second = $updater->update(new PluginScaffoldRequest(slug: 'iikiti-mid', ui: ['editor', 'admin']));
		self::assertSame(['assets/build/esm-entries.json'], $second->updatedFiles);
		self::assertSame(['composer.json', 'phpstan.neon'], $second->skippedFiles);
		$esmAfter = json_decode((string) file_get_contents($this->tempDir.'/assets/build/esm-entries.json'), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($esmAfter);
		self::assertCount(2, $esmAfter);
	}

	public function testSkipsEsmWhenNoUiSelectedAndIsNoOpForDeveloperTarget(): void
	{
		$this->writeFixtures();
		$esmBefore = (string) file_get_contents($this->tempDir.'/assets/build/esm-entries.json');
		$updater = new RootWiringUpdater($this->tempDir);

		$devResult = $updater->update(new PluginScaffoldRequest(
			slug: 'acme-dev',
			target: PluginScaffoldRequest::TARGET_DEVELOPER,
			vendor: 'Acme',
			ui: ['editor'],
		));
		self::assertSame([], $devResult->updatedFiles);
		self::assertSame([], $devResult->skippedFiles);
		self::assertSame([], $devResult->manualSteps);

		$noUiResult = $updater->update(new PluginScaffoldRequest(slug: 'iikiti-no-ui'));
		self::assertSame(['composer.json', 'phpstan.neon'], $noUiResult->updatedFiles);
		self::assertSame($esmBefore, file_get_contents($this->tempDir.'/assets/build/esm-entries.json'));
	}

	public function testSymlinkRootFileFallsBackToManualStepWithoutModifyingTarget(): void
	{
		$this->writeFixtures();
		$outside = sys_get_temp_dir().'/iikiti-wiring-outside-'.bin2hex(random_bytes(4)).'.neon';
		$outsideContent = "parameters:\n\tpaths:\n\t\t- plugins/iikiti-custom-css/src\n";
		file_put_contents($outside, $outsideContent);

		try {
			unlink($this->tempDir.'/phpstan.neon');
			symlink($outside, $this->tempDir.'/phpstan.neon');

			$updater = new RootWiringUpdater($this->tempDir);
			$result = $updater->update(new PluginScaffoldRequest(slug: 'iikiti-link-guard'));

			self::assertSame(['composer.json'], $result->updatedFiles);
			self::assertCount(1, $result->manualSteps);
			self::assertStringContainsString('phpstan.neon', $result->manualSteps[0]);
			self::assertSame($outsideContent, file_get_contents($outside));
		} finally {
			if (is_link($this->tempDir.'/phpstan.neon')) {
				unlink($this->tempDir.'/phpstan.neon');
			}
			if (is_file($outside)) {
				unlink($outside);
			}
		}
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
