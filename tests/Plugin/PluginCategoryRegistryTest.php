<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActionMatcher;
use iikiti\CMS\Plugin\PluginActionRegistry;
use iikiti\CMS\Plugin\PluginCategoryMatcher;
use iikiti\CMS\Plugin\PluginCategoryRegistry;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use PHPUnit\Framework\TestCase;

final class PluginCategoryRegistryTest extends TestCase
{
	public function testFindsPluginsByCategoryAndSecondaryOverlaps(): void
	{
		$firewall = $this->manifest('acme-firewall', 'security.firewall', ['security.monitor', 'security.logging']);
		$csp = $this->manifest('iikiti-csp', 'security.csp', ['security.monitor']);
		$telemetry = $this->manifest('iikiti-telemetry', 'telemetry', ['observability.metrics']);

		$manager = $this->createStub(PluginManager::class);
		$manager->method('getInstalled')->willReturn([
			$firewall->slug => ['manifest' => $firewall, 'path' => '/tmp/fw', 'installInfo' => null],
			$csp->slug => ['manifest' => $csp, 'path' => '/tmp/csp', 'installInfo' => null],
			$telemetry->slug => ['manifest' => $telemetry, 'path' => '/tmp/tel', 'installInfo' => null],
		]);

		$actionRegistry = new PluginActionRegistry($manager, new PluginActionMatcher());
		$registry = new PluginCategoryRegistry($actionRegistry, new PluginCategoryMatcher());

		$allSecurity = $registry->findByCategory('security', includeSubcategories: true);
		self::assertSame(['acme-firewall', 'iikiti-csp'], array_map(static fn (PluginManifest $m): string => $m->slug, $allSecurity));

		$site = new Site();
		$config = $site->getConfiguration();
		$config->enablePlugin($firewall->slug);
		$site->setConfiguration($config);

		$siteSecurity = $registry->findByCategory('security', site: $site, includeSubcategories: true);
		self::assertSame(['acme-firewall'], array_map(static fn (PluginManifest $m): string => $m->slug, $siteSecurity));

		$overlaps = $registry->findSecondaryOverlaps($firewall->slug);
		self::assertCount(1, $overlaps);
		self::assertSame('iikiti-csp', $overlaps[0]->pluginSlug);
		self::assertSame('security.monitor', $overlaps[0]->category);

		$siteOverlaps = $registry->findSecondaryOverlaps($firewall->slug, $site);
		self::assertSame([], $siteOverlaps);
	}

	/**
	 * @param list<string> $secondary
	 */
	private function manifest(string $slug, string $primary, array $secondary = []): PluginManifest
	{
		return PluginManifest::fromArray([
			'name' => ucfirst($slug),
			'slug' => $slug,
			'namespace' => 'Acme\\'.str_replace('-', '', ucwords($slug, '-')),
			'bundle_class' => 'Acme\\'.str_replace('-', '', ucwords($slug, '-')).'\\Bundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => $primary,
			'secondary_categories' => $secondary,
		]);
	}
}
