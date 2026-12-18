<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Transfer\Blueprint;

use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\NavigationMenu;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Transfer\Blueprint\SiteBlueprintRegistry;
use iikiti\CMS\Transfer\SiteTransferCatalog;
use PHPUnit\Framework\TestCase;

final class SiteBlueprintRegistryTest extends TestCase
{
	private SiteBlueprintRegistry $registry;

	protected function setUp(): void
	{
		$this->registry = new SiteBlueprintRegistry(dirname(__DIR__, 4).'/config/blueprints');
	}

	public function testAllFiveCuratedBlueprintsAreDiscoverableAndValid(): void
	{
		$all = $this->registry->all();
		$slugs = array_map(static fn ($bp): string => $bp->slug, $all);

		self::assertSame(['blog', 'corporate', 'docs-portal', 'intranet', 'storefront'], $slugs);

		foreach ($all as $blueprint) {
			$bundle = $this->registry->readBundle($blueprint);
			$header = $bundle['header'];
			$records = $bundle['records'];

			self::assertSame(1, $header['version']);
			self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $header['sourceInstanceId']);
			self::assertNotEmpty($records, sprintf('Blueprint "%s" should contain records.', $blueprint->slug));

			$seenIds = [(string) $header['sourceSiteId'] => true];
			foreach ($records as $record) {
				$type = (string) ($record['type'] ?? '');
				self::assertNotSame('', $type);
				self::assertFalse(str_starts_with($type, 'table:'), sprintf('Blueprint "%s" should not reference global/plugin tables directly.', $blueprint->slug));
				self::assertFalse(is_a($type, UploadedDigitalAsset::class, true), sprintf('Blueprint "%s" must not contain UploadedDigitalAsset records.', $blueprint->slug));

				$sourceId = (string) ($record['sourceId'] ?? '');
				self::assertMatchesRegularExpression('/^\d+$/', $sourceId);

				$props = is_array($record['properties'] ?? null) ? $record['properties'] : [];

				// Verify canonical entity property contracts.
				if (ContentTypeDefinition::class === $type) {
					self::assertArrayHasKey('field_schema', $props);
					self::assertIsArray($props['field_schema']);
					self::assertNotEmpty($props['field_schema']);
				}
				if (Taxonomy::class === $type) {
					self::assertArrayHasKey('label', $props);
					self::assertIsString($props['label']);
				}
				if (NavigationMenu::class === $type) {
					self::assertArrayHasKey('name', $props);
					self::assertIsString($props['name']);
				}
				if (ReusableBlock::class === $type) {
					self::assertArrayHasKey('blocks', $props);
					self::assertIsArray($props['blocks']);
					self::assertArrayHasKey('main', $props['blocks']);
				}

				// Ensure no sensitive property or field names are included in starter blueprints.
				foreach (array_keys(is_array($record['fields'] ?? null) ? $record['fields'] : []) as $field) {
					self::assertFalse(SiteTransferCatalog::isSensitiveName((string) $field), sprintf('Sensitive field "%s" in blueprint "%s".', $field, $blueprint->slug));
				}
				foreach (array_keys($props) as $prop) {
					self::assertFalse(SiteTransferCatalog::isSensitiveName((string) $prop), sprintf('Sensitive property "%s" in blueprint "%s".', $prop, $blueprint->slug));
				}

				// Verify parent-first reference ordering for known ID reference fields.
				if (Site::class !== $type && is_array($record['fields'] ?? null)) {
					foreach (['parentId', 'menuId', 'targetId', 'taxonomyId'] as $refKey) {
						$refVal = $record['fields'][$refKey] ?? null;
						if (is_string($refVal) && ctype_digit($refVal)) {
							self::assertArrayHasKey($refVal, $seenIds, sprintf('Blueprint "%s" record %s references %s=%s before it appears.', $blueprint->slug, $sourceId, $refKey, $refVal));
						}
					}
				}
				if (is_array($record['taxonomyTermIds'] ?? null)) {
					foreach ($record['taxonomyTermIds'] as $termId) {
						self::assertArrayHasKey((string) $termId, $seenIds, sprintf('Blueprint "%s" record %s references term %s before it appears.', $blueprint->slug, $sourceId, (string) $termId));
					}
				}

				$seenIds[$sourceId] = true;
			}

			$counts = $this->registry->summarizeCounts($blueprint);
			self::assertArrayHasKey('Page', $counts);
			self::assertArrayHasKey('NavigationMenu', $counts);
			self::assertArrayHasKey('NavigationMenuItem', $counts);
		}
	}

	public function testRejectsInvalidOrUnknownSlugs(): void
	{
		self::assertFalse($this->registry->has('../etc/passwd'));
		self::assertFalse($this->registry->has('nonexistent-blueprint'));

		$this->expectException(\InvalidArgumentException::class);
		$this->registry->get('../etc/passwd');
	}

	public function testSanitizesTourStepsByStrippingHtmlAndUnknownKeys(): void
	{
		$tmpDir = sys_get_temp_dir().'/iikiti-bp-test-'.bin2hex(random_bytes(4));
		$bpDir = $tmpDir.'/custom-bp';
		mkdir($bpDir, 0o775, true);
		try {
			file_put_contents($bpDir.'/blueprint.json', json_encode([
				'slug' => 'custom-bp',
				'name' => 'Custom',
				'tourStepsAdmin' => [
					[
						'target' => 'admin.nav.sites',
						'placement' => 'invalid-placement',
						'title' => 'Safe Title',
						'content' => 'Safe Content',
						'html' => true,
						'before' => [['type' => 'evil']],
					],
				],
			], JSON_THROW_ON_ERROR));
			file_put_contents($bpDir.'/bundle.ndjson', json_encode([
				'kind' => 'manifest',
				'version' => 1,
				'sourceInstanceId' => '11111111-1111-4111-8111-111111111111',
				'sourceSiteId' => '1',
				'types' => [],
			], JSON_THROW_ON_ERROR)."\n");

			$registry = new SiteBlueprintRegistry($tmpDir);
			$bp = $registry->get('custom-bp');

			self::assertSame([
				[
					'target' => 'admin.nav.sites',
					'placement' => 'bottom',
					'title' => 'Safe Title',
					'content' => 'Safe Content',
				],
			], $bp->tourStepsAdmin);
		} finally {
			@unlink($bpDir.'/blueprint.json');
			@unlink($bpDir.'/bundle.ndjson');
			@rmdir($bpDir);
			@rmdir($tmpDir);
		}
	}
}
