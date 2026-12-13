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
	}
}
