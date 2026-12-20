<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use PHPUnit\Framework\TestCase;

/**
 * Enforces that ALL first-party plugin documentation lives under `plugins/{slug}/docs/`
 * and never under a centralized top-level `docs/plugins/` directory.
 */
final class PluginDocsLocationComplianceTest extends TestCase
{
	public function testTopLevelDocsPluginsDirectoryDoesNotExist(): void
	{
		$root = dirname(__DIR__, 2);
		$legacyDir = $root.'/docs/plugins';

		self::assertDirectoryDoesNotExist(
			$legacyDir,
			'Plugin documentation must live under plugins/{slug}/docs/, not top-level docs/plugins/.',
		);
	}

	public function testEveryFirstPartyPluginHasDocsDirectoryWithMarkdown(): void
	{
		$root = dirname(__DIR__, 2);
		$manifests = glob($root.'/plugins/*/plugin.json');
		self::assertIsArray($manifests);
		self::assertNotEmpty($manifests);

		$missing = [];
		foreach ($manifests as $manifestPath) {
			$pluginDir = dirname($manifestPath);
			$slug = basename($pluginDir);
			$docsDir = $pluginDir.'/docs';
			$markdownFiles = is_dir($docsDir) ? glob($docsDir.'/*.md') : false;
			if (!is_dir($docsDir) || false === $markdownFiles || [] === $markdownFiles) {
				$missing[] = $slug;
			}
		}

		self::assertSame(
			[],
			$missing,
			'Every first-party plugin must contain documentation under plugins/{slug}/docs/*.md: '.implode(', ', $missing),
		);
	}
}
