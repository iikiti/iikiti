<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\Pwa;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\Extension\Pwa\Cache\CachingPresetCatalog;
use iikiti\Extension\Pwa\Manifest\WebManifestBuilder;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;
use iikiti\Extension\Pwa\Settings\PwaSettingsValidator;
use PHPUnit\Framework\TestCase;

final class PwaPhase2UnitTest extends TestCase
{
	public function testPresetCatalogUsesHashedBuildRegexNeverBarePrefix(): void
	{
		foreach ([CachingPresetCatalog::PRESET_STATIC_SITE, CachingPresetCatalog::PRESET_DOCS_PORTAL] as $preset) {
			$rules = CachingPresetCatalog::resolveRules($preset);
			self::assertNotEmpty($rules);
			foreach ($rules as $rule) {
				if (CachingPresetCatalog::STRATEGY_CACHE_FIRST === $rule['strategy']) {
					self::assertSame(CachingPresetCatalog::HASHED_BUILD_ASSET_REGEX, $rule['pathPattern'] ?? null);
				}
			}
		}

		self::assertTrue(CachingPresetCatalog::isUnHashedBuildPath('/build/'));
		self::assertTrue(CachingPresetCatalog::isUnHashedBuildPath('/build/importmap.json'));
		self::assertTrue(CachingPresetCatalog::isUnHashedBuildPath('/build/manifest.json'));
		self::assertTrue(CachingPresetCatalog::isUnHashedBuildPath('/build/entrypoints.json'));
		self::assertTrue(CachingPresetCatalog::isUnHashedBuildPath('/build/images/favicon.png'));
		self::assertFalse(CachingPresetCatalog::isUnHashedBuildPath('/build/app.a1b2c3d4.js'));
	}

	public function testSettingsValidatorRejectsUnsafePathsColorsAndUnHashedCacheFirst(): void
	{
		$validator = new PwaSettingsValidator();
		$schema = iterator_to_array(new PwaSettingsSchemaProvider()->getSettingsSchemas())[0];

		$valid = $validator->validate($schema, SettingsScope::Site, 1, [
			'name' => 'My Docs',
			'shortName' => 'Docs',
			'startUrl' => '/',
			'themeColor' => '#1e293b',
			'backgroundColor' => '#ffffff',
			'precacheUrls' => ['/docs/getting-started'],
			'routeRules' => [
				['pathPrefix' => '/docs/', 'strategy' => 'stale_while_revalidate', 'maxEntries' => 100, 'maxAgeSeconds' => 3600],
			],
		], []);
		self::assertSame([], $valid);

		$invalid = $validator->validate($schema, SettingsScope::Site, 1, [
			'startUrl' => '//evil.example/path',
			'themeColor' => 'red',
			'precacheUrls' => ['/admin/users', '/docs/../secret', 'https://evil.example/x'],
			'routeRules' => [
				['pathPrefix' => '/build/', 'strategy' => 'cache_first', 'maxEntries' => 50, 'maxAgeSeconds' => 3600],
				['pathPrefix' => '/_pwa/config', 'strategy' => 'network_first', 'maxEntries' => 50, 'maxAgeSeconds' => 3600],
			],
		], []);
		self::assertNotEmpty($invalid);
		self::assertCount(7, $invalid);
	}

	public function testWebManifestBuilderIncludesRequiredFieldsAndSkipsMissingIcons(): void
	{
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, '7');
		$site->setProperty('title', 'Acme Docs');
		$site->setProperty('locale', 'en-US');

		$builder = new WebManifestBuilder();
		$manifest = $builder->build($site, [
			'name' => 'Acme Documentation',
			'shortName' => 'AcmeDocs',
			'startUrl' => '/docs/',
			'display' => 'standalone',
			'orientation' => 'any',
			'themeColor' => '#0f172a',
			'backgroundColor' => '#ffffff',
			'icon192AssetId' => '999',
		]);

		self::assertSame('/docs/', $manifest['id']);
		self::assertSame('/docs/', $manifest['start_url']);
		self::assertSame('/', $manifest['scope']);
		self::assertSame('Acme Documentation', $manifest['name']);
		self::assertSame('AcmeDocs', $manifest['short_name']);
		self::assertSame('en-US', $manifest['lang']);
		self::assertSame('auto', $manifest['dir']);
		self::assertSame([], $manifest['icons']);
	}

	public function testCacheVersionIsNotReadOnlyInSchema(): void
	{
		$schema = iterator_to_array(new PwaSettingsSchemaProvider()->getSettingsSchemas())[0];
		$fields = $schema->fieldsByKey();
		self::assertArrayHasKey('cacheVersion', $fields);
		self::assertSame('int', $fields['cacheVersion']->type);
		self::assertFalse($fields['cacheVersion']->readOnly);
	}
}
