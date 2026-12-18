<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManifest;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Pure planner that turns a validated {@see PluginScaffoldRequest} into a
 * {@see PluginScaffoldPlan} containing all rendered files and the validated
 * {@see PluginManifest}.
 *
 * Performs zero filesystem I/O.
 */
#[When('dev')]
#[When('test')]
final class PluginScaffoldPlanner
{
	/**
	 * UI targets that require a corresponding PHP contract stub so the
	 * generated UI entry is wired to a real runtime consumer.
	 *
	 * @var array<string, string>
	 */
	private const array UI_IMPLIED_STUBS = [
		'admin' => 'admin',
		'site' => 'page-render',
	];

	public function __construct(
		private readonly PluginContractStubCatalog $catalog,
		private readonly ScaffoldTemplateRenderer $renderer,
	) {
	}

	public function plan(PluginScaffoldRequest $request): PluginScaffoldPlan
	{
		$effectiveWith = $request->with;
		$impliedStubs = [];

		foreach ($request->ui as $uiKey) {
			if (!isset(self::UI_IMPLIED_STUBS[$uiKey])) {
				continue;
			}
			$impliedStub = self::UI_IMPLIED_STUBS[$uiKey];
			if (!in_array($impliedStub, $effectiveWith, true)) {
				$effectiveWith[] = $impliedStub;
				$impliedStubs[] = $impliedStub;
			}
		}

		// Fail fast if any required core interface/class was renamed or removed.
		$this->catalog->assertContractsExist($effectiveWith);

		// Build and validate manifest BEFORE rendering any templates so generator
		// rules and loader rules stay strictly in sync.
		$manifestData = $this->buildManifestArray($request);
		$manifest = PluginManifest::fromArray($manifestData);

		$isBundled = PluginScaffoldRequest::TARGET_BUNDLED === $request->target;
		$pluginRelativeDir = $isBundled ?
			PluginLoader::BUILTIN_DIR.'/'.$request->slug :
			PluginLoader::INSTALLED_DIR.'/'.$request->slug;
		$testsRelativeDir = $isBundled ?
			'tests/Plugin/'.$request->pascalName :
			null;
		$testNamespace = $isBundled ?
			PluginScaffoldNaming::bundledTestNamespace($request->pascalName) :
			PluginScaffoldNaming::developerTestNamespace($request->namespace);

		$context = [
			'target' => $request->target,
			'slug' => $request->slug,
			'slug_snake' => PluginScaffoldNaming::toSnakeCase($request->slug),
			'audit_action' => PluginScaffoldNaming::toAuditActionName($request->slug),
			'pascal' => $request->pascalName,
			'name' => $request->name,
			'vendor' => $request->vendor,
			'namespace' => $request->namespace,
			'bundle_class' => $request->bundleClass,
			'test_namespace' => $testNamespace,
			'description' => $request->description,
			'ui' => $request->ui,
			'has_admin_ui' => in_array('admin', $request->ui, true),
			'has_site_ui' => in_array('site', $request->ui, true),
			'has_dbobject' => in_array('dbobject', $effectiveWith, true),
		];

		$files = [];

		// plugin.json is serialized via json_encode (never templated); .iikiti-install.json is never written.
		$files[] = new ScaffoldFile(
			relativePath: PluginManifest::FILENAME,
			contents: json_encode($manifestData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
			tree: ScaffoldFile::TREE_PLUGIN,
		);

		$files[] = new ScaffoldFile(
			relativePath: 'config/services.yaml',
			contents: $this->renderer->render('services.yaml.twig', $context),
			tree: ScaffoldFile::TREE_PLUGIN,
		);

		$files[] = new ScaffoldFile(
			relativePath: sprintf('src/%sBundle.php', $request->pascalName),
			contents: $this->renderer->render('bundle.php.twig', $context),
			tree: ScaffoldFile::TREE_PLUGIN,
		);

		foreach ($request->ui as $uiKey) {
			$files[] = new ScaffoldFile(
				relativePath: sprintf('assets/%s/index.js', $uiKey),
				contents: $this->renderer->render(sprintf('assets_%s.js.twig', $uiKey), $context),
				tree: ScaffoldFile::TREE_PLUGIN,
			);
		}

		foreach ($effectiveWith as $stubKey) {
			$entry = $this->catalog->get($stubKey);
			foreach ($entry['files'] as $fileSpec) {
				$files[] = new ScaffoldFile(
					relativePath: $this->interpolatePath($fileSpec['path'], $request),
					contents: $this->renderer->render($fileSpec['template'], $context),
					tree: ScaffoldFile::TREE_PLUGIN,
				);
			}
		}

		if (!$isBundled) {
			$files[] = new ScaffoldFile(
				relativePath: 'composer.json',
				contents: $this->buildDeveloperComposerJson($request, $testNamespace),
				tree: ScaffoldFile::TREE_PLUGIN,
			);
			$files[] = new ScaffoldFile(
				relativePath: 'README.md',
				contents: $this->renderer->render('developer/README.md.twig', $context),
				tree: ScaffoldFile::TREE_PLUGIN,
			);
			$files[] = new ScaffoldFile(
				relativePath: 'phpunit.xml.dist',
				contents: $this->renderer->render('developer/phpunit.xml.dist.twig', $context),
				tree: ScaffoldFile::TREE_PLUGIN,
			);
			$files[] = new ScaffoldFile(
				relativePath: 'tests/bootstrap.php',
				contents: $this->renderer->render('developer/tests_bootstrap.php.twig', $context),
				tree: ScaffoldFile::TREE_PLUGIN,
			);
		}

		$testTree = $isBundled ? ScaffoldFile::TREE_TESTS : ScaffoldFile::TREE_PLUGIN;
		$testPrefix = $isBundled ? '' : 'tests/';

		$files[] = new ScaffoldFile(
			relativePath: $testPrefix.sprintf('%sBundleTest.php', $request->pascalName),
			contents: $this->renderer->render('tests/bundle_test.php.twig', $context),
			tree: $testTree,
		);

		foreach ($effectiveWith as $stubKey) {
			$entry = $this->catalog->get($stubKey);
			$files[] = new ScaffoldFile(
				relativePath: $testPrefix.$this->interpolatePath($entry['testFilename'], $request),
				contents: $this->renderer->render($entry['testTemplate'], $context),
				tree: $testTree,
			);
		}

		return new PluginScaffoldPlan(
			request: $request,
			manifest: $manifest,
			pluginRelativeDir: $pluginRelativeDir,
			testsRelativeDir: $testsRelativeDir,
			effectiveWith: $effectiveWith,
			impliedStubs: $impliedStubs,
			files: $files,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildManifestArray(PluginScaffoldRequest $request): array
	{
		$isBundled = PluginScaffoldRequest::TARGET_BUNDLED === $request->target;
		$data = [
			'name' => $request->name,
			'slug' => $request->slug,
			'namespace' => $request->namespace,
			'bundle_class' => $request->bundleClass,
			'version' => '0.1.0',
			'iikiti_version' => '^1.0',
			'activation_mode' => $request->activationMode,
			'scope' => $request->scope,
			'primary_category' => $request->primaryCategory,
			'description' => $request->description,
			'authors' => [
				['name' => $request->vendor],
			],
			'license' => $isBundled ? 'MIT' : 'proprietary',
			'edition' => PluginManifest::EDITION_STANDARD,
		];

		if ([] !== $request->secondaryCategories) {
			$data['secondary_categories'] = $request->secondaryCategories;
		}

		if (in_array('editor', $request->ui, true)) {
			$data['editor_ui'] = [
				'entry' => sprintf('/admin-plugins/%s/dist/editor.js', $request->slug),
			];
		}

		if (in_array('admin', $request->ui, true)) {
			$data['admin_ui'] = [
				'entry' => sprintf('/admin-plugins/%s/dist/admin.js', $request->slug),
			];
		}

		if (in_array('site', $request->ui, true)) {
			$data['site_ui'] = [
				'entry' => sprintf('/plugin-assets/%s/dist/site.js', $request->slug),
			];
		}

		return $data;
	}

	private function buildDeveloperComposerJson(PluginScaffoldRequest $request, string $testNamespace): string
	{
		$vendorSlug = strtolower(preg_replace('/[^a-zA-Z0-9-]+/', '-', $request->vendor) ?? $request->vendor);
		$composer = [
			'name' => sprintf('%s/%s', trim($vendorSlug, '-'), $request->slug),
			'description' => '' !== $request->description ? $request->description : $request->name,
			'type' => 'iikiti-plugin',
			'license' => 'proprietary',
			'autoload' => [
				'psr-4' => [
					$request->namespace.'\\' => 'src/',
				],
			],
			'autoload-dev' => [
				'psr-4' => [
					$testNamespace.'\\' => 'tests/',
				],
			],
		];

		return json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
	}

	private function interpolatePath(string $pattern, PluginScaffoldRequest $request): string
	{
		return str_replace(
			['{Pascal}', '{slug}'],
			[$request->pascalName, $request->slug],
			$pattern,
		);
	}
}
