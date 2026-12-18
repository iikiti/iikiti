<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\Exception\PluginPrimaryCategoryConflictException;
use iikiti\CMS\Plugin\Lifecycle\PluginLifecycleHandler;
use iikiti\CMS\Plugin\PluginActionMatcher;
use iikiti\CMS\Plugin\PluginAutoloader;
use iikiti\CMS\Plugin\PluginContainerRebuilder;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Query\QueryBuilderFactory;
use PHPUnit\Framework\TestCase;

final class PluginManagerCategoryConflictTest extends TestCase
{
	private string $tempDir;

	/** @var list<string> */
	private array $registeredNamespaces = [];

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-cat-loader-'.bin2hex(random_bytes(4));
		mkdir($this->tempDir.'/plugins', 0o755, true);
		mkdir($this->tempDir.'/cms/extensions/installed', 0o755, true);
		mkdir($this->tempDir.'/cms/extensions/active', 0o755, true);
	}

	protected function tearDown(): void
	{
		foreach ($this->registeredNamespaces as $ns) {
			PluginAutoloader::unregister($ns);
		}
		if (is_dir($this->tempDir)) {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::CHILD_FIRST,
			);
			foreach ($it as $item) {
				/** @var \SplFileInfo $item */
				if ($item->isLink() || $item->isFile()) {
					@unlink($item->getPathname());
				} else {
					@rmdir($item->getPathname());
				}
			}
			@rmdir($this->tempDir);
		}
	}

	public function testLoaderRejectsDuplicatePrimaryCategoryInActivePlugins(): void
	{
		$this->writeMinimalPlugin($this->tempDir.'/cms/extensions/installed/acme-fw-a', 'acme-fw-a', 'Acme\\FwA', 'FwABundle', 'security.firewall');
		$this->writeMinimalPlugin($this->tempDir.'/cms/extensions/installed/acme-fw-b', 'acme-fw-b', 'Acme\\FwB', 'FwBBundle', 'security.firewall');
		symlink($this->tempDir.'/cms/extensions/installed/acme-fw-a', $this->tempDir.'/cms/extensions/active/acme-fw-a');
		symlink($this->tempDir.'/cms/extensions/installed/acme-fw-b', $this->tempDir.'/cms/extensions/active/acme-fw-b');

		$loader = new PluginLoader($this->tempDir, new PluginValidator());
		$discovered = $loader->discover();

		self::assertCount(1, $discovered);
		self::assertCount(1, $loader->getErrors());
		self::assertStringContainsString('security.firewall', $loader->getErrors()[0]);
	}

	public function testLoaderRejectsActivePluginCollidingWithBundledPrimaryCategory(): void
	{
		$this->writeMinimalPlugin($this->tempDir.'/plugins/iikiti-fw-core', 'iikiti-fw-core', 'iikiti\\FwCore', 'FwCoreBundle', 'security.firewall');
		$this->writeMinimalPlugin($this->tempDir.'/cms/extensions/installed/acme-fw-ext', 'acme-fw-ext', 'Acme\\FwExt', 'FwExtBundle', 'security.firewall');
		symlink($this->tempDir.'/cms/extensions/installed/acme-fw-ext', $this->tempDir.'/cms/extensions/active/acme-fw-ext');

		$loader = new PluginLoader($this->tempDir, new PluginValidator());
		$discovered = $loader->discover();

		self::assertCount(1, $discovered);
		self::assertSame('iikiti-fw-core', $discovered[0]['manifest']->slug);
		self::assertCount(1, $loader->getErrors());
		self::assertStringContainsString('security.firewall', $loader->getErrors()[0]);
	}

	public function testPluginManagerEnforcesPrimaryConflictAndBuiltInPrecedence(): void
	{
		$this->writeMinimalPlugin($this->tempDir.'/plugins/iikiti-fw-main', 'iikiti-fw-main', 'iikiti\\FwMain', 'FwMainBundle', 'security.firewall', ['security.monitor']);
		$this->writeMinimalPlugin($this->tempDir.'/cms/extensions/installed/acme-fw-dup', 'acme-fw-dup', 'Acme\\FwDup', 'FwDupBundle', 'security.firewall', ['security.logging']);
		$this->writeMinimalPlugin($this->tempDir.'/cms/extensions/installed/acme-monitor', 'acme-monitor', 'Acme\\Monitor', 'MonitorBundle', 'security.audit', ['security.monitor']);

		$manager = $this->createManager();
		$installed = $manager->getInstalled();

		// Built-in plugin is NOT blocked by an inactive manual drop-in with the same primary category.
		self::assertNull($manager->getPrimaryCategoryConflict($installed['iikiti-fw-main']['manifest']));

		// Manual drop-in IS blocked by the built-in plugin, even with overrideConflicts: true.
		$conflict = $manager->getPrimaryCategoryConflict($installed['acme-fw-dup']['manifest']);
		self::assertNotNull($conflict);
		self::assertSame('iikiti-fw-main', $conflict->pluginSlug);

		// Secondary overlaps are reported cleanly without blocking.
		$warnings = $manager->getSecondaryCategoryWarnings($installed['acme-monitor']['manifest']);
		self::assertCount(1, $warnings);
		self::assertSame('iikiti-fw-main', $warnings[0]['plugin']);
		self::assertSame('security.monitor', $warnings[0]['category']);

		$this->expectException(PluginPrimaryCategoryConflictException::class);
		$manager->activateForAllSites('acme-fw-dup', overrideConflicts: true);
	}

	public function testPrimaryCategoryConflictExceptionSanitizesHeaderPayload(): void
	{
		$exception = new PluginPrimaryCategoryConflictException(
			candidateSlug: 'acme-fw-b',
			primaryCategory: 'security.firewall',
			conflictingPluginSlug: 'acme-fw-a',
			conflictingPluginName: "Acme\x7fFirewall\r\n".str_repeat('X', 200),
		);

		$payload = $exception->toArray();
		self::assertSame('security.firewall', $payload['category']);
		self::assertSame('security.firewall', $payload['primaryCategory']);
		self::assertSame('acme-fw-a', $payload['plugin']);
		self::assertLessThanOrEqual(128, strlen($payload['pluginName']));
		self::assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $payload['pluginName']);
	}

	private function createManager(): PluginManager
	{
		$loader = new PluginLoader($this->tempDir, new PluginValidator());

		$entityManager = $this->createStub(EntityManagerInterface::class);

		return new PluginManager(
			loader: $loader,
			validator: new PluginValidator(),
			registry: new PluginRegistry([]),
			actionMatcher: new PluginActionMatcher(),
			lifecycle: $this->createStub(PluginLifecycleHandler::class),
			rebuilder: $this->createStub(PluginContainerRebuilder::class),
			queryBuilderFactory: new \ReflectionClass(QueryBuilderFactory::class)->newInstanceWithoutConstructor(),
			entityManager: $entityManager,
			environment: 'test',
			allowNonApproved: true,
		);
	}

	/**
	 * @param list<string> $secondary
	 */
	private function writeMinimalPlugin(
		string $dir,
		string $slug,
		string $namespace,
		string $bundleName,
		string $primaryCategory,
		array $secondary = [],
	): void {
		$this->registeredNamespaces[] = $namespace;
		mkdir($dir.'/src', 0o755, true);
		$manifest = [
			'name' => $slug,
			'slug' => $slug,
			'namespace' => $namespace,
			'bundle_class' => $namespace.'\\'.$bundleName,
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => $primaryCategory,
			'secondary_categories' => $secondary,
		];
		file_put_contents($dir.'/'.PluginManifest::FILENAME, json_encode($manifest, JSON_THROW_ON_ERROR));
		file_put_contents(
			$dir.'/src/'.$bundleName.'.php',
			sprintf("<?php\nnamespace %s;\nuse iikiti\\CMS\\Plugin\\PluginBundle;\nfinal class %s extends PluginBundle {}\n", $namespace, $bundleName),
		);
	}
}
