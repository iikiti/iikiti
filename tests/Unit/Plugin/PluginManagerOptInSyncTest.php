<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use iikiti\CMS\Plugin\PluginInstallInfo;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginSource;
use PHPUnit\Framework\TestCase;

final class PluginManagerOptInSyncTest extends TestCase
{
	public function testDevAndLocalAutoIncludeOnlyTrustedOptInPlugins(): void
	{
		foreach (['dev', 'local'] as $env) {
			$manager = $this->makeManager($env);
			$slugs = array_keys($this->invokeCollect($manager, false));
			sort($slugs);

			self::assertSame(['opt-builtin', 'opt-store', 'req-builtin'], $slugs, sprintf('Unexpected slugs for env=%s', $env));
		}
	}

	public function testProdAndTestExcludeInactiveOptInUnlessExplicitFlagPassedAndStillExcludeUntrusted(): void
	{
		foreach (['prod', 'test'] as $env) {
			$manager = $this->makeManager($env);

			$defaultSlugs = array_keys($this->invokeCollect($manager, false));
			sort($defaultSlugs);
			self::assertSame(['req-builtin'], $defaultSlugs, sprintf('Unexpected default slugs for env=%s', $env));

			$explicitSlugs = array_keys($this->invokeCollect($manager, true));
			sort($explicitSlugs);
			self::assertSame(['opt-builtin', 'opt-store', 'req-builtin'], $explicitSlugs, sprintf('Unexpected explicit slugs for env=%s', $env));
		}
	}

	private function makeManager(string $environment): PluginManager
	{
		$query = $this->createStub(Query::class);
		$query->method('setParameters')->willReturnSelf();
		$query->method('setFirstResult')->willReturnSelf();
		$query->method('setMaxResults')->willReturnSelf();
		$query->method('getResult')->willReturn([]);
		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('createQuery')->willReturn($query);

		$ref = new \ReflectionClass(PluginManager::class);
		/** @var PluginManager $manager */
		$manager = $ref->newInstanceWithoutConstructor();
		$ref->getProperty('environment')->setValue($manager, $environment);
		$ref->getProperty('entityManager')->setValue($manager, $em);

		$installed = [
			'req-builtin' => $this->entry('req-builtin', PluginManifest::ACTIVATION_REQUIRED, PluginSource::BuiltIn, true),
			'opt-builtin' => $this->entry('opt-builtin', PluginManifest::ACTIVATION_OPT_IN, PluginSource::BuiltIn, true),
			'opt-store' => $this->entry('opt-store', PluginManifest::ACTIVATION_OPT_IN, PluginSource::IikitiStore, false),
			'opt-manual' => $this->entry('opt-manual', PluginManifest::ACTIVATION_OPT_IN, PluginSource::Manual, false),
			'opt-third-party' => $this->entry('opt-third-party', PluginManifest::ACTIVATION_OPT_IN, PluginSource::ThirdParty, false),
		];
		$ref->getProperty('installedCache')->setValue($manager, $installed);

		return $manager;
	}

	/**
	 * @return array<string, array{manifest: PluginManifest, source: PluginSource}>
	 */
	private function invokeCollect(PluginManager $manager, bool $includeOptIn): array
	{
		$method = new \ReflectionMethod(PluginManager::class, 'collectActivePluginPackages');
		/** @var array<string, array{manifest: PluginManifest, source: PluginSource}> $res */
		$res = $method->invoke($manager, [], $includeOptIn);

		return $res;
	}

	/**
	 * @return array{manifest: PluginManifest, path: string, installInfo: PluginInstallInfo, builtIn: bool}
	 */
	private function entry(string $slug, string $mode, PluginSource $source, bool $builtIn): array
	{
		$ns = 'Acme\\'.str_replace('-', '', ucwords($slug, '-'));
		$manifest = PluginManifest::fromArray([
			'name' => $slug,
			'slug' => $slug,
			'namespace' => $ns,
			'bundle_class' => $ns.'\\TestBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'activation_mode' => $mode,
			'scope' => PluginManifest::SCOPE_SITE,
			'primary_category' => 'testing.'.$slug,
			'composer_require' => ['vendor/'.$slug => '^1.0'],
		]);

		return [
			'manifest' => $manifest,
			'path' => '/tmp/'.$slug,
			'installInfo' => new PluginInstallInfo(
				slug: $slug,
				version: '1.0.0',
				source: $source,
			),
			'builtIn' => $builtIn,
		];
	}
}
