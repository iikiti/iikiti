<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Plugin\PluginManifest;
use PHPUnit\Framework\TestCase;

/**
 * Architectural compliance test verifying plugin privacy manifests and ensuring
 * Twig templates in plugins do not emit ungated external <script> or <iframe> tags.
 */
final class ConsentComplianceTest extends TestCase
{
	public function testAllPluginManifestsParseWithValidPrivacyMetadata(): void
	{
		$root = dirname(__DIR__, 2).'/plugins';
		$entries = scandir($root);
		self::assertIsArray($entries);

		$checked = 0;
		foreach ($entries as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}
			$manifestPath = $root.'/'.$entry.'/plugin.json';
			if (!is_file($manifestPath)) {
				continue;
			}

			$decoded = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
			self::assertIsArray($decoded);
			++$checked;

			if (!isset($decoded['privacy'])) {
				continue;
			}
			$manifest = PluginManifest::fromArray($decoded);

			foreach (($manifest->privacy['categories'] ?? []) as $cat) {
				self::assertTrue(ConsentCategory::isValid((string) $cat), sprintf('Invalid category "%s" in %s', (string) $cat, $manifestPath));
			}
		}

		self::assertGreaterThan(0, $checked);
	}

	public function testFirstPartyTrackingAndEmbedPluginsDeclarePrivacyMetadata(): void
	{
		$requiredSlugs = [
			'consent-management',
			'iikiti-embeds',
			'iikiti-content-optimization',
			'iikiti-marketing-attribution',
			'iikiti-experiments',
		];

		$root = dirname(__DIR__, 2).'/plugins';
		foreach ($requiredSlugs as $slug) {
			$manifestPath = $root.'/'.$slug.'/plugin.json';
			self::assertFileExists($manifestPath);
			$decoded = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
			$manifest = PluginManifest::fromArray($decoded);
			self::assertNotEmpty($manifest->privacy, sprintf('Plugin "%s" must declare a "privacy" block in plugin.json.', $slug));
		}
	}

	public function testPluginTwigTemplatesDoNotEmitUngatedExternalScriptsOrIframes(): void
	{
		$root = dirname(__DIR__, 2).'/plugins';
		$violations = [];

		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $fileInfo) {
			if (!$fileInfo instanceof \SplFileInfo || 'twig' !== $fileInfo->getExtension()) {
				continue;
			}
			$path = str_replace('\\', '/', $fileInfo->getPathname());
			$contents = (string) file_get_contents($path);

			if (1 === preg_match('/<script\b[^>]*\bsrc\s*=\s*["\']https?:\/\//i', $contents) &&
				!str_contains($contents, 'data-consent-category') &&
				!str_contains($contents, 'type="text/plain"')
			) {
				$violations[] = $path.': external <script src="http..."> without consent gating';
			}

			if (1 === preg_match('/<iframe\b[^>]*\bsrc\s*=\s*["\']https?:\/\//i', $contents) &&
				!str_contains($contents, 'iikiti_consent_embed') &&
				!str_contains($contents, 'data-consent-')
			) {
				$violations[] = $path.': external <iframe src="http..."> without consent gating';
			}
		}

		self::assertSame([], $violations, "Ungated external scripts/iframes found in plugin Twig templates:\n".implode("\n", $violations));
	}
}
