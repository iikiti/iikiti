<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManifest;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Guards against silent collisions before scaffolding writes any files.
 *
 * Checks root `composer.json` PSR-4 mappings, all discovered plugin manifests,
 * the target plugin directory, and (for bundled plugins) the host test directory.
 */
#[When('dev')]
#[When('test')]
final class PluginScaffoldConflictDetector
{
	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
		private readonly PluginLoader $pluginLoader,
	) {
	}

	/**
	 * Return all human-readable collision descriptions for the request.
	 *
	 * @return list<string>
	 */
	public function detect(PluginScaffoldRequest $request): array
	{
		$conflicts = [];
		$normalizedRequestNs = strtolower(trim($request->namespace, '\\'));

		$composerPath = $this->projectDir.'/composer.json';
		if (is_file($composerPath)) {
			$raw = file_get_contents($composerPath);
			if (false !== $raw) {
				try {
					$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
					if (is_array($decoded) && isset($decoded['autoload']['psr-4']) && is_array($decoded['autoload']['psr-4'])) {
						foreach ($decoded['autoload']['psr-4'] as $prefix => $path) {
							if (!is_string($prefix)) {
								continue;
							}
							if (strtolower(trim($prefix, '\\')) === $normalizedRequestNs) {
								$conflicts[] = sprintf(
									'Namespace "%s" is already registered in composer.json autoload.psr-4 as "%s".',
									$request->namespace,
									$prefix,
								);
								break;
							}
						}
					}
				} catch (\JsonException) {
					// Invalid composer.json is handled separately by RootWiringUpdater if needed.
				}
			}
		}

		$checkedSlugs = [];
		foreach ($this->pluginLoader->discover() as $discovered) {
			$manifest = $discovered['manifest'];
			$checkedSlugs[strtolower($manifest->slug)] = true;
			if (strtolower($manifest->slug) === strtolower($request->slug)) {
				$conflicts[] = sprintf(
					'Plugin slug "%s" is already used by discovered plugin "%s" at "%s".',
					$request->slug,
					$manifest->name,
					$discovered['path'],
				);
			}
			if (strtolower(trim($manifest->namespace, '\\')) === $normalizedRequestNs) {
				$conflicts[] = sprintf(
					'Namespace "%s" is already used by discovered plugin "%s" (slug "%s").',
					$request->namespace,
					$manifest->name,
					$manifest->slug,
				);
			}
			if ('' !== $manifest->primaryCategory && $manifest->primaryCategory === $request->primaryCategory) {
				$conflicts[] = sprintf(
					'Primary category "%s" is already claimed by plugin "%s" (slug "%s").',
					$request->primaryCategory,
					$manifest->name,
					$manifest->slug,
				);
			}
		}

		// Also scan inactive developer/store plugins under cms/extensions/installed/.
		$installedRoot = $this->pluginLoader->getInstalledPath();
		if (is_dir($installedRoot)) {
			$entries = scandir($installedRoot);
			if (false !== $entries) {
				foreach ($entries as $entry) {
					if ('.' === $entry || '..' === $entry) {
						continue;
					}
					$manifestPath = $installedRoot.'/'.$entry.'/'.PluginManifest::FILENAME;
					if (!is_file($manifestPath)) {
						continue;
					}
					try {
						$manifest = PluginManifest::fromFile($manifestPath);
					} catch (\Throwable) {
						continue;
					}
					if (isset($checkedSlugs[strtolower($manifest->slug)])) {
						continue;
					}
					$checkedSlugs[strtolower($manifest->slug)] = true;
					if ('' !== $manifest->primaryCategory && $manifest->primaryCategory === $request->primaryCategory) {
						$conflicts[] = sprintf(
							'Primary category "%s" is already claimed by installed plugin "%s" (slug "%s").',
							$request->primaryCategory,
							$manifest->name,
							$manifest->slug,
						);
					}
				}
			}
		}

		$pluginRelativeDir = PluginScaffoldRequest::TARGET_BUNDLED === $request->target ?
			PluginLoader::BUILTIN_DIR.'/'.$request->slug :
			PluginLoader::INSTALLED_DIR.'/'.$request->slug;
		$pluginTargetPath = $this->projectDir.'/'.$pluginRelativeDir;
		if (file_exists($pluginTargetPath) || is_link($pluginTargetPath)) {
			$conflicts[] = sprintf('Target plugin directory "%s" already exists.', $pluginRelativeDir);
		}

		if (PluginScaffoldRequest::TARGET_BUNDLED === $request->target) {
			$testsRelativeDir = 'tests/Plugin/'.$request->pascalName;
			$testsTargetPath = $this->projectDir.'/'.$testsRelativeDir;
			if (file_exists($testsTargetPath) || is_link($testsTargetPath)) {
				$conflicts[] = sprintf('Target test directory "%s" already exists.', $testsRelativeDir);
			}
		}

		return $conflicts;
	}

	/**
	 * @throws PluginException when one or more conflicts are detected
	 */
	public function assertNoConflicts(PluginScaffoldRequest $request): void
	{
		$conflicts = $this->detect($request);
		if ([] !== $conflicts) {
			throw new PluginException("Cannot scaffold plugin due to conflicts:\n- ".implode("\n- ", $conflicts));
		}
	}
}
