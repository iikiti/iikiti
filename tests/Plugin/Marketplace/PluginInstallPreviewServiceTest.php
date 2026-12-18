<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Marketplace;

use iikiti\CMS\Plugin\Marketplace\PluginInstallPreviewService;
use iikiti\CMS\Plugin\PluginCategoryOverlap;
use iikiti\CMS\Plugin\PluginDownloader;
use iikiti\CMS\Plugin\PluginInstallInfo;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginState;
use PHPUnit\Framework\TestCase;

final class PluginInstallPreviewServiceTest extends TestCase
{
	public function testPreviewEnableIncludesPrimaryConflictAndSecondaryWarnings(): void
	{
		$manifest = PluginManifest::fromArray([
			'name' => 'Acme Firewall',
			'slug' => 'acme-firewall',
			'namespace' => 'Acme\\FirewallPreview',
			'bundle_class' => 'Acme\\FirewallPreview\\FirewallPreviewBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'security.firewall',
			'secondary_categories' => ['security.monitor'],
		]);

		$manager = $this->createStub(PluginManager::class);
		$manager->method('getInstalled')->willReturn([
			'acme-firewall' => [
				'manifest' => $manifest,
				'path' => sys_get_temp_dir(),
				'installInfo' => new PluginInstallInfo('acme-firewall', '1.0.0', PluginSource::Manual, state: PluginState::Published),
				'builtIn' => false,
			],
		]);
		$manager->method('getActivationConflicts')->willReturn([]);
		$manager->method('getPrimaryCategoryConflict')->willReturn(new PluginCategoryOverlap(
			pluginSlug: 'iikiti-fw',
			pluginName: 'iikiti Firewall',
			category: 'security.firewall',
			candidateRole: 'primary',
			existingRole: 'primary',
		));
		$manager->method('getSecondaryCategoryWarnings')->willReturn([[
			'plugin' => 'iikiti-csp',
			'pluginName' => 'CSP Reporting',
			'category' => 'security.monitor',
			'candidateRole' => 'secondary',
			'existingRole' => 'secondary',
		]]);

		$service = new PluginInstallPreviewService(
			$this->createStub(PluginDownloader::class),
			$manager,
		);

		$result = $service->preview('acme-firewall', mode: 'enable');

		self::assertSame('security.firewall', $result['manifest']['primaryCategory']);
		self::assertSame(['security.monitor'], $result['manifest']['secondaryCategories']);
		self::assertSame('security', $result['manifest']['category']);
		self::assertSame('iikiti-fw', $result['primaryCategoryConflict']['plugin']);
		self::assertCount(1, $result['categoryWarnings']);
		self::assertSame('iikiti-csp', $result['categoryWarnings'][0]['plugin']);
	}
}
