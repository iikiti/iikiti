<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginValidator;
use PHPUnit\Framework\TestCase;

final class BuiltinPluginManifestValidationTest extends TestCase
{
	public function testAllBuiltinPluginManifestsDiscoverWithoutErrors(): void
	{
		$projectDir = dirname(__DIR__, 2);
		$loader = new PluginLoader($projectDir, new PluginValidator());
		$plugins = $loader->discover();

		self::assertNotEmpty($plugins);
		self::assertSame(
			[],
			$loader->getErrors(),
			'All built-in plugin.json manifests must validate cleanly so Kernel::discoverPlugins() writes iikiti_plugin_boot.php.',
		);

		$seenPrimary = [];
		foreach ($plugins as $plugin) {
			$manifest = $plugin['manifest'];
			self::assertNotSame('', $manifest->primaryCategory, sprintf('Bundled plugin "%s" must declare a primary_category.', $manifest->slug));
			self::assertArrayNotHasKey(
				$manifest->primaryCategory,
				$seenPrimary,
				sprintf('Duplicate bundled primary_category "%s" on "%s" and "%s".', $manifest->primaryCategory, $manifest->slug, $seenPrimary[$manifest->primaryCategory] ?? ''),
			);
			$seenPrimary[$manifest->primaryCategory] = $manifest->slug;

			if ('theme' === $manifest->kind) {
				self::assertSame('theme.'.$manifest->slug, $manifest->primaryCategory);
				self::assertContains('theme', $manifest->secondaryCategories);
			}
		}
	}
}
