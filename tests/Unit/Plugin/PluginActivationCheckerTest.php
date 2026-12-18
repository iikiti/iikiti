<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\Configuration;
use PHPUnit\Framework\TestCase;

final class PluginActivationCheckerTest extends TestCase
{
	public function testTransitiveSiteDependenciesMustAllBeActive(): void
	{
		$registry = $this->makeRegistry([
			$this->makeManifestArray('iikiti-ecommerce-core', [], PluginManifest::SCOPE_SITE, PluginManifest::ACTIVATION_OPT_IN),
			$this->makeManifestArray('iikiti-ecommerce-catalog', ['iikiti-ecommerce-core' => '^1.0'], PluginManifest::SCOPE_SITE, PluginManifest::ACTIVATION_OPT_IN),
			$this->makeManifestArray('iikiti-ecommerce-inventory', ['iikiti-ecommerce-core' => '^1.0', 'iikiti-ecommerce-catalog' => '^1.0'], PluginManifest::SCOPE_SITE, PluginManifest::ACTIVATION_OPT_IN),
		]);

		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class));

		$siteMissingCore = $this->makeSiteWithActivePlugins(['iikiti-ecommerce-inventory', 'iikiti-ecommerce-catalog']);
		self::assertFalse($checker->isActiveForSite('iikiti-ecommerce-inventory', $siteMissingCore));
		self::assertFalse($checker->isActiveForSite('iikiti-ecommerce-catalog', $siteMissingCore));

		$siteAll = $this->makeSiteWithActivePlugins(['iikiti-ecommerce-core', 'iikiti-ecommerce-catalog', 'iikiti-ecommerce-inventory']);
		self::assertTrue($checker->isActiveForSite('iikiti-ecommerce-core', $siteAll));
		self::assertTrue($checker->isActiveForSite('iikiti-ecommerce-catalog', $siteAll));
		self::assertTrue($checker->isActiveForSite('iikiti-ecommerce-inventory', $siteAll));
	}

	public function testSiteScopedPluginDependingOnApplicationScopedPlugin(): void
	{
		$registryOptIn = $this->makeRegistry([
			$this->makeManifestArray('app-dep', [], PluginManifest::SCOPE_APPLICATION, PluginManifest::ACTIVATION_OPT_IN),
			$this->makeManifestArray('site-plugin', ['app-dep' => '^1.0'], PluginManifest::SCOPE_SITE, PluginManifest::ACTIVATION_OPT_IN),
		]);
		$checkerOptIn = new PluginActivationChecker($registryOptIn, self::createStub(SiteRegistry::class));
		$site = $this->makeSiteWithActivePlugins(['site-plugin']);

		self::assertFalse($checkerOptIn->isActiveForSite('site-plugin', $site));

		$registryDefaultOn = $this->makeRegistry([
			$this->makeManifestArray('app-dep', [], PluginManifest::SCOPE_APPLICATION, PluginManifest::ACTIVATION_DEFAULT_ON),
			$this->makeManifestArray('site-plugin', ['app-dep' => '^1.0'], PluginManifest::SCOPE_SITE, PluginManifest::ACTIVATION_OPT_IN),
		]);
		$checkerDefaultOn = new PluginActivationChecker($registryDefaultOn, self::createStub(SiteRegistry::class));

		self::assertTrue($checkerDefaultOn->isActiveForSite('site-plugin', $site));
	}

	public function testCyclicDependenciesFailClosedWithoutInfiniteLoop(): void
	{
		$registry = $this->makeRegistry([
			$this->makeManifestArray('plugin-a', ['plugin-b' => '^1.0'], PluginManifest::SCOPE_SITE, PluginManifest::ACTIVATION_OPT_IN),
			$this->makeManifestArray('plugin-b', ['plugin-a' => '^1.0'], PluginManifest::SCOPE_SITE, PluginManifest::ACTIVATION_OPT_IN),
		]);

		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class));
		$site = $this->makeSiteWithActivePlugins(['plugin-a', 'plugin-b']);

		self::assertFalse($checker->isActiveForSite('plugin-a', $site));
		self::assertFalse($checker->isActiveForSite('plugin-b', $site));
	}

	public function testMissingDependencyFailsClosed(): void
	{
		$registry = $this->makeRegistry([
			$this->makeManifestArray('orphan-plugin', ['nonexistent-dep' => '^1.0'], PluginManifest::SCOPE_SITE, PluginManifest::ACTIVATION_OPT_IN),
		]);

		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class));
		$site = $this->makeSiteWithActivePlugins(['orphan-plugin']);

		self::assertFalse($checker->isActiveForSite('orphan-plugin', $site));
	}

	/**
	 * @param list<array<string, mixed>> $manifests
	 */
	private function makeRegistry(array $manifests): PluginRegistry
	{
		$plugins = [];
		foreach ($manifests as $manifest) {
			$slug = (string) $manifest['slug'];
			$plugins[$slug] = ['manifest' => $manifest, 'path' => '/tmp/'.$slug];
		}

		return new PluginRegistry($plugins);
	}

	/**
	 * @param array<string, string> $dependencies
	 *
	 * @return array<string, mixed>
	 */
	private function makeManifestArray(
		string $slug,
		array $dependencies,
		string $scope,
		string $activationMode,
	): array {
		return [
			'name' => $slug,
			'slug' => $slug,
			'namespace' => 'iikiti\\Extension\\Test',
			'bundle_class' => 'iikiti\\Extension\\Test\\TestBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
			'scope' => $scope,
			'activation_mode' => $activationMode,
			'dependencies' => $dependencies,
		];
	}

	/**
	 * @param list<string> $activePlugins
	 */
	private function makeSiteWithActivePlugins(array $activePlugins): Site
	{
		$config = new Configuration(['plugins' => ['active' => $activePlugins]]);
		$site = self::createStub(Site::class);
		$site->method('getConfiguration')->willReturn($config);

		return $site;
	}
}
