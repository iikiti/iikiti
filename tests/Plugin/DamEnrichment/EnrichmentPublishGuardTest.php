<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\DamEnrichment;

use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Exception\DigitalAssetPublishBlockedException;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\DamEnrichment\Entity\DamEnrichmentProposal;
use iikiti\Extension\DamEnrichment\Guard\EnrichmentPublishGuard;
use iikiti\Extension\DamEnrichment\Repository\DamEnrichmentProposalRepository;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfigResolver;
use PHPUnit\Framework\TestCase;

final class EnrichmentPublishGuardTest extends TestCase
{
	public function testBlocksPublishWhenGateEnabledAndActivePendingProposalExists(): void
	{
		$config = new Configuration([]);
		$config->set('plugins', [
			DamEnrichmentConfig::PLUGIN_SLUG => [
				'enabled' => true,
				'requireReviewBeforePublish' => true,
			],
		]);
		$config->enablePlugin(DamEnrichmentConfig::PLUGIN_SLUG);

		$app = new Application();
		$app->setConfiguration($config);

		$asset = new UploadedDigitalAsset('Hero', 'image/jpeg', 'tok1');
		$ref = new \ReflectionProperty($asset, 'id');
		$ref->setValue($asset, 42);

		$proposal = new DamEnrichmentProposal(42, ['en']);
		$proposal->setWorkflowInstanceId(99);

		$guard = $this->createGuard($app, $proposal);

		$this->expectException(DigitalAssetPublishBlockedException::class);
		$guard->assertCanPublish($asset);
	}

	public function testAllowsPublishWhenGateDisabledOrNoActiveProposal(): void
	{
		$config = new Configuration([]);
		$config->set('plugins', [
			DamEnrichmentConfig::PLUGIN_SLUG => [
				'enabled' => true,
				'requireReviewBeforePublish' => false,
			],
		]);
		$config->enablePlugin(DamEnrichmentConfig::PLUGIN_SLUG);

		$app = new Application();
		$app->setConfiguration($config);

		$asset = new UploadedDigitalAsset('Hero', 'image/jpeg', 'tok1');
		$ref = new \ReflectionProperty($asset, 'id');
		$ref->setValue($asset, 42);

		$proposal = new DamEnrichmentProposal(42, ['en']);
		$proposal->setWorkflowInstanceId(99);

		$guard = $this->createGuard($app, $proposal);
		$guard->assertCanPublish($asset);
		self::addToAssertionCount(1);
	}

	private function createGuard(Application $app, ?DamEnrichmentProposal $activeProposal): EnrichmentPublishGuard
	{
		$appRepo = self::createStub(ApplicationRepository::class);
		$appRepo->method('findAll')->willReturn([$app]);
		$appRegistry = self::createStub(ApplicationRegistry::class);
		$appRegistry->method('getCurrent')->willReturn($app);
		$appRegistry->method('hasCurrentApplication')->willReturn(true);

		$resolver = new DamEnrichmentConfigResolver($appRegistry, $appRepo);
		$registry = new PluginRegistry([
			DamEnrichmentConfig::PLUGIN_SLUG => [
				'manifest' => [
					'name' => 'AI DAM Enrichment',
					'slug' => DamEnrichmentConfig::PLUGIN_SLUG,
					'namespace' => 'iikiti\\Extension\\DamEnrichment',
					'bundle_class' => 'iikiti\\Extension\\DamEnrichment\\DamEnrichmentBundle',
					'version' => '1.0.0',
					'iikiti_version' => '>=1.0.0',
					'primary_category' => 'testing.fixture',
					'activation_mode' => PluginManifest::ACTIVATION_OPT_IN,
					'scope' => PluginManifest::SCOPE_APPLICATION,
				],
				'path' => '/tmp',
			],
		]);
		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class), $appRegistry);

		$proposalRepo = self::createStub(DamEnrichmentProposalRepository::class);
		$proposalRepo->method('findActivePendingByAsset')->willReturn($activeProposal);

		return new EnrichmentPublishGuard($resolver, $checker, $proposalRepo);
	}
}
