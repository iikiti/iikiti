<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

use iikiti\CMS\Plugin\Exception\PluginException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Discovers core-bundled and active plugins and turns them into registered bundles.
 *
 * Used directly by {@see \iikiti\CMS\Kernel::registerBundles()} (where no DI
 * container exists yet) and as a service by plugin management commands.
 */
class PluginLoader
{
	public const BUILTIN_DIR = 'plugins';
	public const ACTIVE_DIR = 'cms/extensions/active';
	public const INSTALLED_DIR = 'cms/extensions/installed';
	public const CACHE_DIR = 'cms/extensions/cache';
	public const INSTALL_INFO_FILE = '.iikiti-install.json';

	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
		private readonly PluginValidator $validator,
	) {
	}

	/** @var list<string> */
	private array $errors = [];

	/**
	 * Problems encountered during the most recent discover() call.
	 *
	 * @return list<string>
	 */
	public function getErrors(): array
	{
		return $this->errors;
	}

	public function getActivePath(): string
	{
		return $this->projectDir.'/'.self::ACTIVE_DIR;
	}

	public function getBuiltinPath(): string
	{
		return $this->projectDir.'/'.self::BUILTIN_DIR;
	}

	public function getInstalledPath(): string
	{
		return $this->projectDir.'/'.self::INSTALLED_DIR;
	}

	public function getCachePath(): string
	{
		return $this->projectDir.'/'.self::CACHE_DIR;
	}

	/**
	 * Register PSR-4 autoloaders for bundled and active plugins without
	 * instantiating bundles.
	 *
	 * Required very early in the kernel boot: the cached bundle list
	 * (`*.bundles.php`) instantiates bundle classes directly, before
	 * registerBundles() runs. This must therefore execute first.
	 */
	public function registerAutoloaders(): void
	{
		$this->discoverBundledPlugins();

		$activePath = $this->getActivePath();
		if (!is_dir($activePath)) {
			return;
		}

		$entries = scandir($activePath);
		if (false === $entries) {
			return;
		}

		foreach ($entries as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}

			$linkPath = $activePath.'/'.$entry;
			if (!is_link($linkPath)) {
				continue;
			}

			try {
				$target = $this->validator->resolveSymlinkTarget($linkPath, $this->getInstalledPath());
				$manifest = PluginManifest::fromFile($target.'/'.PluginManifest::FILENAME);
				PluginAutoloader::registerPlugin($manifest, $target);
			} catch (\Throwable) {
				// Discovery will surface the error; skip here so we never block
				// the kernel from booting.
				continue;
			}
		}
	}

	/**
	 * Discover every built-in and active plugin.
	 *
	 * Returns plugin metadata without instantiating bundle classes; use
	 * {@see instantiate()} when actual bundle instances are required (i.e. when
	 * yielding them from the kernel). This keeps the warm-container boot path
	 * cheap.
	 *
	 * @return list<array{manifest: PluginManifest, path: string, installInfo: PluginInstallInfo, allowReservedNamespace: bool}>
	 *
	 * @throws PluginException when a plugin is present but invalid
	 */
	public function discover(): array
	{
		$this->errors = [];
		$discovered = $this->discoverBundledPlugins();
		$knownSlugs = array_fill_keys(array_map(static fn (array $plugin): string => $plugin['manifest']->slug, $discovered), true);
		$knownPrimaryCategories = [];
		foreach ($discovered as $bundledPlugin) {
			$primary = $bundledPlugin['manifest']->primaryCategory;
			if ('' !== $primary) {
				$knownPrimaryCategories[$primary] = $bundledPlugin['manifest']->slug;
			}
		}

		$activePath = $this->getActivePath();
		if (!is_dir($activePath)) {
			return $discovered;
		}

		$entries = scandir($activePath);
		if (false === $entries) {
			return $discovered;
		}

		foreach ($entries as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}

			$linkPath = $activePath.'/'.$entry;
			if (!is_link($linkPath)) {
				continue;
			}

			try {
				$target = $this->validator->resolveSymlinkTarget($linkPath, $this->getInstalledPath());
				$manifest = PluginManifest::fromFile($target.'/'.PluginManifest::FILENAME);
				if (isset($knownSlugs[$manifest->slug])) {
					throw new PluginException(sprintf('Installed plugin slug "%s" conflicts with a bundled plugin.', $manifest->slug));
				}
				if ('' !== $manifest->primaryCategory && isset($knownPrimaryCategories[$manifest->primaryCategory])) {
					throw new PluginException(sprintf('Installed plugin "%s" declares primary category "%s", which is already claimed by "%s".', $manifest->slug, $manifest->primaryCategory, $knownPrimaryCategories[$manifest->primaryCategory]));
				}
				$plugin = $this->loadPlugin($linkPath, $target, $manifest);
				$knownSlugs[$manifest->slug] = true;
				if ('' !== $manifest->primaryCategory) {
					$knownPrimaryCategories[$manifest->primaryCategory] = $manifest->slug;
				}
				$discovered[] = $plugin;
			} catch (PluginException $exception) {
				// Never let one broken plugin break the host site; surface the
				// problem through getErrors() instead.
				$this->errors[] = sprintf('[%s] %s', $entry, $exception->getMessage());
			}
		}

		return $discovered;
	}

	/**
	 * Public accessor for built-in plugins shipped under `plugins/`.
	 *
	 * @return list<array{manifest: PluginManifest, path: string, installInfo: PluginInstallInfo, allowReservedNamespace: bool}>
	 */
	public function discoverBundled(): array
	{
		return $this->discoverBundledPlugins();
	}

	/**
	 * Load first-party plugin packages shipped with the application. These are
	 * always active core components and do not use the install/activation symlink
	 * lifecycle reserved for downloaded plugins.
	 *
	 * @return list<array{manifest: PluginManifest, path: string, installInfo: PluginInstallInfo, allowReservedNamespace: bool}>
	 */
	private function discoverBundledPlugins(): array
	{
		$root = $this->getBuiltinPath();
		if (!is_dir($root)) {
			return [];
		}

		$entries = scandir($root);
		if (false === $entries) {
			return [];
		}

		$plugins = [];
		$knownSlugs = [];
		$knownPrimaryCategories = [];
		foreach ($entries as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}

			$path = $root.'/'.$entry;
			if (is_link($path) || !is_dir($path) || !is_file($path.'/'.PluginManifest::FILENAME)) {
				continue;
			}

			try {
				$realPath = realpath($path);
				$realRoot = realpath($root);
				if (false === $realPath || false === $realRoot || !str_starts_with($realPath, $realRoot.DIRECTORY_SEPARATOR)) {
					throw new PluginException(sprintf('Bundled plugin "%s" resolves outside the built-in plugin directory.', $entry));
				}

				$manifest = PluginManifest::fromFile($realPath.'/'.PluginManifest::FILENAME);
				if ($manifest->slug !== $entry) {
					throw new PluginException(sprintf('Bundled plugin directory "%s" must match manifest slug "%s".', $entry, $manifest->slug));
				}
				if (isset($knownSlugs[$manifest->slug])) {
					throw new PluginException(sprintf('Built-in plugin slug "%s" is declared more than once.', $manifest->slug));
				}
				if ('' !== $manifest->primaryCategory && isset($knownPrimaryCategories[$manifest->primaryCategory])) {
					throw new PluginException(sprintf('Built-in plugin "%s" declares primary category "%s", which is already claimed by "%s".', $manifest->slug, $manifest->primaryCategory, $knownPrimaryCategories[$manifest->primaryCategory]));
				}
				$this->validator->validateManifest($manifest, true);
				PluginAutoloader::registerPlugin($manifest, $realPath);
				$this->validator->validateBundleClass($manifest, $realPath);
				$knownSlugs[$manifest->slug] = true;
				if ('' !== $manifest->primaryCategory) {
					$knownPrimaryCategories[$manifest->primaryCategory] = $manifest->slug;
				}
				$plugins[] = [
					'manifest' => $manifest,
					'path' => $realPath,
					'installInfo' => new PluginInstallInfo(
						$manifest->slug,
						$manifest->version,
						PluginSource::BuiltIn,
						state: PluginState::Published,
					),
					'allowReservedNamespace' => true,
				];
			} catch (PluginException $exception) {
				$this->errors[] = sprintf('[%s] %s', $entry, $exception->getMessage());
			}
		}

		return $plugins;
	}

	/**
	 * Instantiate a bundle for a discovered plugin.
	 *
	 * @param array{manifest: PluginManifest, path: string, installInfo: PluginInstallInfo, allowReservedNamespace: bool} $plugin
	 */
	public function instantiate(array $plugin): PluginBundle
	{
		PluginAutoloader::registerPlugin($plugin['manifest'], $plugin['path']);

		$bundleClass = $plugin['manifest']->bundleClass;
		$bundle = new $bundleClass();
		if (!$bundle instanceof PluginBundle) {
			throw new PluginException(sprintf('Bundle class "%s" must extend "%s".', $bundleClass, PluginBundle::class));
		}
		$bundle->setPluginManifest($plugin['manifest']);

		return $bundle;
	}

	/**
	 * Discover only the bundle instances, ready to be yielded from the kernel.
	 *
	 * @return list<PluginBundle>
	 */
	public function getBundles(): array
	{
		$bundles = [];
		foreach ($this->discover() as $plugin) {
			$bundles[] = $this->instantiate($plugin);
		}

		return $bundles;
	}

	/**
	 * @return array{manifest: PluginManifest, path: string, installInfo: PluginInstallInfo, allowReservedNamespace: bool}
	 *
	 * @throws PluginException
	 */
	private function loadPlugin(string $linkPath, ?string $resolvedTarget = null, ?PluginManifest $parsedManifest = null): array
	{
		// Throws if the symlink escapes the installed directory.
		$target = $resolvedTarget ?? $this->validator->resolveSymlinkTarget($linkPath, $this->getInstalledPath());

		$manifest = $parsedManifest ?? PluginManifest::fromFile($target.'/'.PluginManifest::FILENAME);
		$installInfo = PluginInstallInfo::fromDirectory($target) ?? PluginInstallInfo::manual($manifest);

		$allowReserved = $installInfo->source->isTrusted();
		$this->validator->validateManifest($manifest, $allowReserved);

		PluginAutoloader::registerPlugin($manifest, $target);
		$this->validator->validateBundleClass($manifest, $target);

		return [
			'manifest' => $manifest,
			'path' => $target,
			'installInfo' => $installInfo,
			'allowReservedNamespace' => $allowReserved,
		];
	}
}
