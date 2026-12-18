<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\State\Provider;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use iikiti\CMS\ApiResource\PluginInfo;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\State\Provider\PluginProvider;
use PHPUnit\Framework\TestCase;

final class PluginProviderTest extends TestCase
{
	public function testProvidePopulatesCategoryFieldsAndWarningsAcrossInstalledPlugins(): void
	{
		$fw = PluginManifest::fromArray([
			'name' => 'Firewall',
			'slug' => 'acme-fw',
			'namespace' => 'Acme\\Fw',
			'bundle_class' => 'Acme\\Fw\\FwBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'security.firewall',
			'secondary_categories' => ['security.monitor'],
		]);
		$csp = PluginManifest::fromArray([
			'name' => 'CSP',
			'slug' => 'iikiti-csp',
			'namespace' => 'iikiti\\Csp',
			'bundle_class' => 'iikiti\\Csp\\CspBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'security.csp',
			'secondary_categories' => ['security.monitor'],
		]);

		$manager = $this->createStub(PluginManager::class);
		$manager->method('getInstalled')->willReturn([
			'acme-fw' => ['manifest' => $fw, 'path' => '/tmp/fw', 'installInfo' => null, 'builtIn' => false],
			'iikiti-csp' => ['manifest' => $csp, 'path' => '/tmp/csp', 'installInfo' => null, 'builtIn' => true],
		]);
		$manager->method('getActiveSiteIdsByPlugin')->willReturn(['acme-fw' => ['1'], 'iikiti-csp' => ['1']]);

		$provider = new PluginProvider($manager, new PluginRegistry([]));

		$item = $provider->provide(new Get(), ['slug' => 'acme-fw']);
		self::assertInstanceOf(PluginInfo::class, $item);
		self::assertSame('security.firewall', $item->primaryCategory);
		self::assertSame(['security.monitor'], $item->secondaryCategories);
		self::assertSame('security', $item->category);
		self::assertCount(1, $item->categoryWarnings);
		self::assertSame('iikiti-csp', $item->categoryWarnings[0]['plugin']);

		$collection = $provider->provide(new GetCollection());
		self::assertIsArray($collection);
		self::assertCount(2, $collection);
	}
}
