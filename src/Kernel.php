<?php

declare(strict_types=1);

namespace iikiti\CMS;

use iikiti\CMS\DependencyInjection\Compiler\DynamicRoleHierarchyPass;
use iikiti\CMS\DependencyInjection\Compiler\TableRegistryCompilerPass;
use iikiti\CMS\Doctrine\UnknownDbObjectClassGenerator;
use iikiti\CMS\Export\Contract\ExportDatasetProviderInterface;
use iikiti\CMS\Plugin\PluginAutoloader;
use iikiti\CMS\Plugin\PluginInstallInfo;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Query\Table\DynamicTableProviderInterface;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\CMS\Service\CspNonceProvider;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Yaml\Yaml;

/**
 * CMS Kernel.
 *
 * Discovers, validates and registers iikiti plugins as full Symfony bundles at
 * compile time (see {@see PluginLoader}).
 *
 * @uses MicroKernelTrait
 */
class Kernel extends BaseKernel implements CompilerPassInterface
{
	use MicroKernelTrait {
		MicroKernelTrait::registerBundles as private __kernelRegisterBundles;
		MicroKernelTrait::configureRoutes as private __kernelConfigureRoutes;
	}

	/**
	 * Plugins discovered during boot.
	 *
	 * @var list<array{
	 *     manifest: PluginManifest,
	 *     path: string,
	 *     installInfo: PluginInstallInfo,
	 *     allowReservedNamespace: bool
	 * }>
	 */
	private array $discoveredPlugins = [];

	/**
	 * Discovery failures, surfaced to admins without breaking the site.
	 *
	 * @var list<string>
	 */
	private array $pluginErrors = [];

	private bool $pluginsDiscovered = false;

	private float $pluginBootDurationMs = 0.0;

	private bool $pluginBootCached = false;

	/**
	 * @return array{duration_ms:float,cached:bool,count:int}
	 */
	public function getPluginBootMetrics(): array
	{
		return [
			'duration_ms' => round($this->pluginBootDurationMs, 3),
			'cached' => $this->pluginBootCached,
			'count' => count($this->discoveredPlugins),
		];
	}

	/**
	 * Load configurations.
	 */
	#[\Override]
	public function process(ContainerBuilder $container): void
	{
		$encoreConfig = Yaml::parseFile(
			$this->getProjectDir().'/config/packages/webpack_encore.yaml'
		);
		$container->setParameter(
			'webpack_encore.output_path',
			$encoreConfig['webpack_encore']['output_path']
		);

		$plugins = [];
		foreach ($this->discoveredPlugins as $plugin) {
			$plugins[$plugin['manifest']->slug] = [
				'manifest' => $plugin['manifest']->toArray(),
				'path' => $plugin['path'],
			];
		}
		$container->setParameter('iikiti.plugins', $plugins);
		$container->setParameter('iikiti.plugins.errors', $this->pluginErrors);

		if ($container->hasDefinition('error_handler.error_renderer.html') && $container->hasDefinition(CspNonceProvider::class)) {
			$nonceClosure = new Definition(\Closure::class)->
				setFactory([CspNonceProvider::class, 'createResolver'])->
				setArguments([new Reference(CspNonceProvider::class)]);
			$container->getDefinition('error_handler.error_renderer.html')->
				addMethodCall('setNonce', [$nonceClosure]);
		}
	}

	/**
	 * Register compiler passes for container compilation.
	 */
	public function build(ContainerBuilder $container): void
	{
		parent::build($container);

		$cacheDir = $container->getParameter('kernel.cache_dir');
		if (is_string($cacheDir) && '' !== $cacheDir) {
			$unknownObjectsDir = $cacheDir.'/'.UnknownDbObjectClassGenerator::CACHE_SUBDIR;
			if (!is_dir($unknownObjectsDir)) {
				@mkdir($unknownObjectsDir, 0o775, true);
			}
			PluginAutoloader::register(UnknownDbObjectClassGenerator::NAMESPACE_PREFIX, $unknownObjectsDir);
		}

		$container->registerForAutoconfiguration(TableProviderInterface::class)->
			addTag('iikiti.query.table_provider');
		$container->registerForAutoconfiguration(DynamicTableProviderInterface::class)->
			addTag('iikiti.query.dynamic_table_provider');
		$container->registerForAutoconfiguration(ExportDatasetProviderInterface::class)->
			addTag('iikiti.export_dataset_provider');

		$container->addCompilerPass(new DynamicRoleHierarchyPass());
		$container->addCompilerPass(new TableRegistryCompilerPass(), PassConfig::TYPE_OPTIMIZE, 100);
	}

	/**
	 * Register plugin autoloaders and metadata before Symfony instantiates the
	 * (possibly cached) bundle list, so plugin bundle classes are always
	 * loadable and their metadata is available to the container.
	 */
	protected function initializeBundles(): void
	{
		$unknownObjectsDir = $this->getCacheDir().'/'.UnknownDbObjectClassGenerator::CACHE_SUBDIR;
		if (!is_dir($unknownObjectsDir)) {
			@mkdir($unknownObjectsDir, 0o775, true);
		}
		PluginAutoloader::register(UnknownDbObjectClassGenerator::NAMESPACE_PREFIX, $unknownObjectsDir);

		$this->discoverPlugins();

		parent::initializeBundles();
	}

	/**
	 * Configure routes for the application and active plugins.
	 */
	protected function configureRoutes(RoutingConfigurator $routes): void
	{
		$this->__kernelConfigureRoutes($routes);
		if (!$this->isConsumerRuntime()) {
			$routes->import($this->getProjectDir().'/config/api_platform_routes.yaml');
		}

		foreach ($this->discoveredPlugins as $plugin) {
			$configDir = $plugin['path'].'/config';
			$imported = false;
			foreach (['routes.php', 'routes.yaml', 'routes.yml'] as $file) {
				$path = $configDir.'/'.$file;
				if (is_file($path)) {
					$routes->import($path);
					$imported = true;
					break;
				}
			}
			if (!$imported && is_dir($configDir.'/routes')) {
				$routes->import($configDir.'/routes', 'directory');
			}

			// Plugins may also expose attribute routes directly from their
			// controllers without any config file.
			$controllerDir = $plugin['path'].'/src/Controller';
			if (is_dir($controllerDir)) {
				$routes->import($controllerDir, 'attribute');
			}
		}
	}

	public function getCacheDir(): string
	{
		$cacheDir = parent::getCacheDir();

		return $this->isConsumerRuntime() ? $cacheDir.'/consumer' : $cacheDir;
	}

	private function isConsumerRuntime(): bool
	{
		return 'consumer' === $this->applicationRole();
	}

	private function applicationRole(): string
	{
		$applicationRole = $_SERVER['APPLICATION_ROLE'] ?? $_ENV['APPLICATION_ROLE'] ?? getenv('APPLICATION_ROLE');

		return is_string($applicationRole) && '' !== $applicationRole ? $applicationRole : 'api';
	}

	/**
	 * Registers core bundles and active plugin bundles.
	 *
	 * Plugins are discovered from `cms/extensions/active/` (symlinks into
	 * `cms/extensions/installed/`), validated, and yielded as Symfony bundles so
	 * they receive full DI, routing and event-subscriber integration.
	 */
	public function registerBundles(): iterable
	{
		$yieldedBundles = [];
		foreach ($this->__kernelRegisterBundles() as $bundle) {
			$yieldedBundles[$bundle::class] = true;
			yield $bundle;
		}

		$this->discoverPlugins();

		$loader = new PluginLoader(
			$this->getProjectDir(),
			new PluginValidator(),
		);

		foreach ($this->discoveredPlugins as $plugin) {
			$bundle = $loader->instantiate($plugin);
			$requiredBundles = array_unique(array_merge(
				$plugin['manifest']->requiredBundles,
				$bundle::getRequiredBundles(),
			));
			foreach ($requiredBundles as $requiredBundleClass) {
				if (!isset($yieldedBundles[$requiredBundleClass]) && class_exists($requiredBundleClass)) {
					$requiredBundle = new $requiredBundleClass();
					if ($requiredBundle instanceof BundleInterface) {
						$yieldedBundles[$requiredBundleClass] = true;
						yield $requiredBundle;
					}
				}
			}

			if (!isset($yieldedBundles[$bundle::class])) {
				$yieldedBundles[$bundle::class] = true;
				yield $bundle;
			}
		}
	}

	private const string PLUGIN_BOOT_CACHE_FILE = 'iikiti_plugin_boot.php';

	/**
	 * Discover active plugins once per kernel boot, tolerating broken plugins.
	 * Uses a compiled PHP boot cache file for OPcache-backed fast startup.
	 */
	private function discoverPlugins(): void
	{
		if ($this->pluginsDiscovered) {
			return;
		}
		$this->pluginsDiscovered = true;
		$startedAt = hrtime(true);

		// Register isolated plugin Composer vendor classmaps/PSR-4 without shadowing root Composer\InstalledVersions.
		$this->registerPluginVendorAutoloader();

		$cacheFile = $this->getCacheDir().'/'.self::PLUGIN_BOOT_CACHE_FILE;
		$loaded = $this->tryLoadPluginBootCache($cacheFile);
		if (null !== $loaded) {
			$this->discoveredPlugins = $loaded;
			$this->pluginErrors = [];
			$this->pluginBootCached = true;
			$this->pluginBootDurationMs = (hrtime(true) - $startedAt) / 1_000_000;

			return;
		}

		$loader = new PluginLoader(
			$this->getProjectDir(),
			new PluginValidator(),
		);

		try {
			$this->discoveredPlugins = $loader->discover();
			$this->pluginErrors = $loader->getErrors();
			if ([] === $this->pluginErrors) {
				$this->writePluginBootCache($cacheFile, $this->discoveredPlugins);
			}
		} catch (\Throwable $exception) {
			// A single broken plugin must never take down the host site. Record
			// the problem so admins can see it, and boot without the plugins.
			$this->discoveredPlugins = [];
			$this->pluginErrors = array_merge($this->pluginErrors, [$exception->getMessage()]);
		} finally {
			$this->pluginBootDurationMs = (hrtime(true) - $startedAt) / 1_000_000;
		}
	}

	private static bool $pluginVendorAutoloadRegistered = false;

	public static function resetPluginVendorAutoloader(): void
	{
		self::$pluginVendorAutoloadRegistered = false;
	}

	/**
	 * Registers isolated plugin Composer packages (`cms/extensions/vendor/`) on an appended
	 * ClassLoader without loading `cms/extensions/vendor/autoload.php`, which would otherwise
	 * overwrite root `Composer\InstalledVersions` and break Symfony Web Profiler.
	 */
	private function registerPluginVendorAutoloader(): void
	{
		if (self::$pluginVendorAutoloadRegistered) {
			return;
		}

		$vendorDir = $this->getProjectDir().'/cms/extensions/vendor';
		$composerDir = $vendorDir.'/composer';
		if (!is_dir($composerDir)) {
			return;
		}
		self::$pluginVendorAutoloadRegistered = true;

		$loader = new \Composer\Autoload\ClassLoader($vendorDir);

		$namespacesFile = $composerDir.'/autoload_namespaces.php';
		if (is_file($namespacesFile)) {
			$map = require $namespacesFile;
			if (is_array($map)) {
				foreach ($map as $namespace => $paths) {
					$loader->set($namespace, $paths);
				}
			}
		}

		$psr4File = $composerDir.'/autoload_psr4.php';
		if (is_file($psr4File)) {
			$psr4Map = require $psr4File;
			if (is_array($psr4Map)) {
				foreach ($psr4Map as $psr4Prefix => $psr4Paths) {
					$loader->setPsr4($psr4Prefix, $psr4Paths);
				}
			}
		}

		$classmapFile = $composerDir.'/autoload_classmap.php';
		if (is_file($classmapFile)) {
			$classMap = require $classmapFile;
			if (is_array($classMap)) {
				$loader->addClassMap($classMap);
			}
		}

		$loader->register(false);

		$filesFile = $composerDir.'/autoload_files.php';
		if (is_file($filesFile)) {
			$includeFiles = require $filesFile;
			if (is_array($includeFiles)) {
				foreach ($includeFiles as $file) {
					if (is_string($file) && is_file($file)) {
						require_once $file;
					}
				}
			}
		}
	}

	/**
	 * @return list<array{manifest: PluginManifest, path: string, installInfo: PluginInstallInfo, allowReservedNamespace: bool}>|null
	 */
	private function tryLoadPluginBootCache(string $cacheFile): ?array
	{
		if (!is_file($cacheFile)) {
			return null;
		}

		try {
			$cached = require $cacheFile;
			if (!is_array($cached) || !is_array($cached['plugins'] ?? null)) {
				return null;
			}

			// Skip filesystem fingerprint checks only in non-debug prod builds.
			if ($this->debug || 'prod' !== $this->environment) {
				$fingerprint = $cached['fingerprint'] ?? null;
				if (!is_array($fingerprint) || !$this->matchesPluginBootFingerprint($fingerprint)) {
					return null;
				}
			}

			$plugins = [];
			foreach ($cached['plugins'] as $entry) {
				if (!is_array($entry) ||
					!is_array($entry['manifest'] ?? null) ||
					!is_string($entry['path'] ?? null) ||
					!is_array($entry['installInfo'] ?? null)) {
					return null;
				}
				$manifest = PluginManifest::fromArray($entry['manifest']);
				$installInfo = PluginInstallInfo::fromArray($entry['installInfo']);
				$path = $entry['path'];
				$plugins[] = [
					'manifest' => $manifest,
					'path' => $path,
					'installInfo' => $installInfo,
					'allowReservedNamespace' => (bool) ($entry['allowReservedNamespace'] ?? false),
				];
			}

			foreach ($plugins as $plugin) {
				PluginAutoloader::registerPlugin($plugin['manifest'], $plugin['path']);
			}

			return $plugins;
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * @param list<array{manifest: PluginManifest, path: string, installInfo: PluginInstallInfo, allowReservedNamespace: bool}> $plugins
	 */
	private function writePluginBootCache(string $cacheFile, array $plugins): void
	{
		$cacheDir = dirname($cacheFile);
		if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0o775, true) && !is_dir($cacheDir)) {
			return;
		}

		$serialized = [];
		$files = [];
		foreach ($plugins as $plugin) {
			$path = $plugin['path'];
			$resolvedPath = realpath($path);
			$realPath = false !== $resolvedPath ? $resolvedPath : $path;
			$manifestPath = $path.'/'.PluginManifest::FILENAME;
			$installInfoPath = $path.'/'.PluginLoader::INSTALL_INFO_FILE;
			$files[$path] = [
				'real' => $realPath,
				'manifest_mtime' => is_file($manifestPath) ? (int) filemtime($manifestPath) : 0,
				'install_mtime' => is_file($installInfoPath) ? (int) filemtime($installInfoPath) : 0,
			];
			$serialized[] = [
				'manifest' => $plugin['manifest']->toArray(),
				'path' => $path,
				'installInfo' => $plugin['installInfo']->toArray(),
				'allowReservedNamespace' => $plugin['allowReservedNamespace'],
			];
		}

		$builtinDir = $this->getProjectDir().'/'.PluginLoader::BUILTIN_DIR;
		$activeDir = $this->getProjectDir().'/'.PluginLoader::ACTIVE_DIR;
		$payload = [
			'fingerprint' => [
				'builtin_dir_mtime' => is_dir($builtinDir) ? (int) filemtime($builtinDir) : 0,
				'active_dir_mtime' => is_dir($activeDir) ? (int) filemtime($activeDir) : 0,
				'files' => $files,
			],
			'plugins' => $serialized,
		];

		$tmp = @tempnam($cacheDir, 'iikiti_plugin_boot_');
		if (false === $tmp) {
			return;
		}
		$content = "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($payload, true).";\n";
		if (false === @file_put_contents($tmp, $content)) {
			@unlink($tmp);

			return;
		}
		@chmod($tmp, 0o664);
		if (!@rename($tmp, $cacheFile)) {
			@unlink($tmp);

			return;
		}
		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($cacheFile, true);
		}
	}

	/**
	 * @param array<string,mixed> $fingerprint
	 */
	private function matchesPluginBootFingerprint(array $fingerprint): bool
	{
		$builtinDir = $this->getProjectDir().'/'.PluginLoader::BUILTIN_DIR;
		$activeDir = $this->getProjectDir().'/'.PluginLoader::ACTIVE_DIR;
		$builtinMtime = is_dir($builtinDir) ? (int) filemtime($builtinDir) : 0;
		$activeMtime = is_dir($activeDir) ? (int) filemtime($activeDir) : 0;
		if (($fingerprint['builtin_dir_mtime'] ?? null) !== $builtinMtime ||
			($fingerprint['active_dir_mtime'] ?? null) !== $activeMtime) {
			return false;
		}

		$files = $fingerprint['files'] ?? null;
		if (!is_array($files)) {
			return false;
		}

		foreach ($files as $path => $meta) {
			if (!is_string($path) || !is_array($meta)) {
				return false;
			}
			if (is_link($path)) {
				$resolved = realpath($path);
				$real = false !== $resolved ? $resolved : $path;
			} elseif (is_dir($path)) {
				$real = $path;
			} else {
				return false;
			}
			if (($meta['real'] ?? null) !== $real) {
				return false;
			}
			$manifestPath = $path.'/'.PluginManifest::FILENAME;
			$installInfoPath = $path.'/'.PluginLoader::INSTALL_INFO_FILE;
			$manifestMtime = is_file($manifestPath) ? (int) filemtime($manifestPath) : 0;
			$installMtime = is_file($installInfoPath) ? (int) filemtime($installInfoPath) : 0;
			if (($meta['manifest_mtime'] ?? null) !== $manifestMtime ||
				($meta['install_mtime'] ?? null) !== $installMtime) {
				return false;
			}
		}

		return true;
	}
}
