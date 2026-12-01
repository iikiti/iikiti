<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Scaffold;

use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\Scaffold\PluginContractStubCatalog;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldPlanner;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldRequest;
use iikiti\CMS\Plugin\Scaffold\ScaffoldFile;
use iikiti\CMS\Plugin\Scaffold\ScaffoldTemplateRenderer;
use PHPUnit\Framework\TestCase;

final class PluginScaffoldPlannerTest extends TestCase
{
	private function createPlanner(): PluginScaffoldPlanner
	{
		return new PluginScaffoldPlanner(
			new PluginContractStubCatalog(),
			new ScaffoldTemplateRenderer(),
		);
	}

	public function testPlansMinimalBundledPlugin(): void
	{
		$request = new PluginScaffoldRequest(slug: 'iikiti-hello-world');
		$plan = $this->createPlanner()->plan($request);

		self::assertSame('plugins/iikiti-hello-world', $plan->pluginRelativeDir);
		self::assertSame('tests/Plugin/HelloWorld', $plan->testsRelativeDir);
		self::assertSame([], $plan->impliedStubs);
		self::assertSame([], $plan->effectiveWith);
		self::assertSame('iikiti-hello-world', $plan->manifest->slug);
		self::assertSame('MIT', $plan->manifest->license);
		self::assertNull($plan->manifest->editorUi);
		self::assertNull($plan->manifest->adminUi);
		self::assertNull($plan->manifest->siteUi);

		$pluginPaths = $this->pathsForTree($plan->files, ScaffoldFile::TREE_PLUGIN);
		$testPaths = $this->pathsForTree($plan->files, ScaffoldFile::TREE_TESTS);

		self::assertSame([
			'plugin.json',
			'config/services.yaml',
			'src/HelloWorldBundle.php',
		], $pluginPaths);
		self::assertSame([
			'HelloWorldBundleTest.php',
		], $testPaths);

		// Never writes .iikiti-install.json
		self::assertNotContains('.iikiti-install.json', $pluginPaths);

		// plugin.json round-trips cleanly through PluginManifest::fromArray()
		$manifestFile = $this->findFile($plan->files, 'plugin.json', ScaffoldFile::TREE_PLUGIN);
		$decoded = json_decode($manifestFile->contents, true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($decoded);
		$reparsed = PluginManifest::fromArray($decoded);
		self::assertSame('iikiti-hello-world', $reparsed->slug);
	}

	public function testAutoImpliesAdminAndPageRenderStubsForAdminAndSiteUi(): void
	{
		$request = new PluginScaffoldRequest(
			slug: 'iikiti-ui-demo',
			ui: ['editor', 'admin', 'site'],
		);
		$plan = $this->createPlanner()->plan($request);

		self::assertSame(['admin', 'page-render'], $plan->impliedStubs);
		self::assertSame(['admin', 'page-render'], $plan->effectiveWith);

		// Verify all three UI manifest entries are wired
		self::assertSame(['entry' => '/admin-plugins/iikiti-ui-demo/dist/editor.js'], $plan->manifest->editorUi);
		self::assertSame(['entry' => '/admin-plugins/iikiti-ui-demo/dist/admin.js'], $plan->manifest->adminUi);
		self::assertSame(['entry' => '/plugin-assets/iikiti-ui-demo/dist/site.js'], $plan->manifest->siteUi);

		$pluginPaths = $this->pathsForTree($plan->files, ScaffoldFile::TREE_PLUGIN);
		self::assertContains('assets/editor/index.js', $pluginPaths);
		self::assertContains('assets/admin/index.js', $pluginPaths);
		self::assertContains('assets/site/index.js', $pluginPaths);
		self::assertContains('src/Admin/UiDemoAdminExtension.php', $pluginPaths);
		self::assertContains('src/Render/UiDemoPageRenderContributor.php', $pluginPaths);

		// Verify site UI page-render contributor is activation-gated
		$pageRender = $this->findFile($plan->files, 'src/Render/UiDemoPageRenderContributor.php', ScaffoldFile::TREE_PLUGIN);
		self::assertStringContainsString('PluginActivationChecker', $pageRender->contents);
		self::assertStringContainsString('/plugin-assets/iikiti-ui-demo/dist/site.js', $pageRender->contents);

		// Verify admin UI extension exposes the admin bundle
		$adminExt = $this->findFile($plan->files, 'src/Admin/UiDemoAdminExtension.php', ScaffoldFile::TREE_PLUGIN);
		self::assertStringContainsString('/admin-plugins/iikiti-ui-demo/dist/admin.js', $adminExt->contents);
	}

	public function testDoesNotDuplicateImpliedStubsWhenAlreadyRequested(): void
	{
		$request = new PluginScaffoldRequest(
			slug: 'iikiti-ui-explicit',
			ui: ['admin', 'site'],
			with: ['admin', 'page-render'],
		);
		$plan = $this->createPlanner()->plan($request);

		self::assertSame([], $plan->impliedStubs);
		self::assertSame(['admin', 'page-render'], $plan->effectiveWith);
	}

	public function testPlansDeveloperPluginWithAllStubsAndExcludesEntityInServicesYaml(): void
	{
		$request = new PluginScaffoldRequest(
			slug: 'acme-everything',
			target: PluginScaffoldRequest::TARGET_DEVELOPER,
			vendor: 'Acme',
			description: 'Full-featured third-party plugin',
			ui: ['editor', 'admin', 'site'],
			with: PluginContractStubCatalog::knownKeys(),
		);
		$plan = $this->createPlanner()->plan($request);

		self::assertSame('cms/extensions/installed/acme-everything', $plan->pluginRelativeDir);
		self::assertNull($plan->testsRelativeDir);
		self::assertSame('proprietary', $plan->manifest->license);
		self::assertSame([], $this->pathsForTree($plan->files, ScaffoldFile::TREE_TESTS));

		$pluginPaths = $this->pathsForTree($plan->files, ScaffoldFile::TREE_PLUGIN);
		self::assertContains('composer.json', $pluginPaths);
		self::assertContains('README.md', $pluginPaths);
		self::assertContains('phpunit.xml.dist', $pluginPaths);
		self::assertContains('tests/bootstrap.php', $pluginPaths);
		self::assertContains('tests/AcmeEverythingBundleTest.php', $pluginPaths);
		self::assertContains('src/Entity/AcmeEverythingItem.php', $pluginPaths);
		self::assertContains('src/Repository/AcmeEverythingItemRepository.php', $pluginPaths);
		self::assertContains('templates/blocks/acme-everything.twig', $pluginPaths);
		self::assertNotContains('.iikiti-install.json', $pluginPaths);

		$servicesYaml = $this->findFile($plan->files, 'config/services.yaml', ScaffoldFile::TREE_PLUGIN);
		self::assertStringContainsString('../src/Entity/', $servicesYaml->contents);

		$composerJson = $this->findFile($plan->files, 'composer.json', ScaffoldFile::TREE_PLUGIN);
		$composerData = json_decode($composerJson->contents, true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($composerData);
		self::assertSame('src/', $composerData['autoload']['psr-4']['Acme\\AcmeEverything\\']);

		$readme = $this->findFile($plan->files, 'README.md', ScaffoldFile::TREE_PLUGIN);
		self::assertStringContainsString('PLUGIN_ALLOW_NON_APPROVED=true', $readme->contents);
		self::assertStringContainsString('@iikiti/ui', $readme->contents);
	}

	public function testLocksInSingleUiMappingsAndOmitsEntityExclusionWithoutDbObject(): void
	{
		$planner = $this->createPlanner();

		$editorPlan = $planner->plan(new PluginScaffoldRequest(slug: 'iikiti-ed-only', ui: ['editor']));
		self::assertSame([], $editorPlan->impliedStubs);
		self::assertSame([], $editorPlan->effectiveWith);
		$servicesYaml = $this->findFile($editorPlan->files, 'config/services.yaml', ScaffoldFile::TREE_PLUGIN);
		self::assertStringNotContainsString('../src/Entity/', $servicesYaml->contents);

		$adminPlan = $planner->plan(new PluginScaffoldRequest(slug: 'iikiti-ad-only', ui: ['admin']));
		self::assertSame(['admin'], $adminPlan->impliedStubs);
		self::assertSame(['admin'], $adminPlan->effectiveWith);

		$sitePlan = $planner->plan(new PluginScaffoldRequest(slug: 'iikiti-si-only', ui: ['site']));
		self::assertSame(['page-render'], $sitePlan->impliedStubs);
		self::assertSame(['page-render'], $sitePlan->effectiveWith);
	}

	/**
	 * @param list<ScaffoldFile> $files
	 *
	 * @return list<string>
	 */
	private function pathsForTree(array $files, string $tree): array
	{
		$paths = [];
		foreach ($files as $file) {
			if ($file->tree === $tree) {
				$paths[] = $file->relativePath;
			}
		}

		return $paths;
	}

	/**
	 * @param list<ScaffoldFile> $files
	 */
	private function findFile(array $files, string $relativePath, string $tree): ScaffoldFile
	{
		foreach ($files as $file) {
			if ($file->relativePath === $relativePath && $file->tree === $tree) {
				return $file;
			}
		}

		self::fail(sprintf('Expected scaffold file "%s" in tree "%s" was not found.', $relativePath, $tree));
	}
}
