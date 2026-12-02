<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\DamEnrichment;

use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use iikiti\Extension\DamEnrichment\Service\TargetLocaleResolver;
use PHPUnit\Framework\TestCase;

final class TargetLocaleResolverTest extends TestCase
{
	public function testDerivesLocalesFromGrantedSitesWithCap(): void
	{
		$site1 = new Site();
		$site1->setConfiguration(new Configuration(['locales' => ['default' => 'en-CA', 'content' => ['en-CA', 'fr-CA']]]));

		$site2 = new Site();
		$site2->setConfiguration(new Configuration(['locales' => ['default' => 'es-MX', 'content' => ['fr-CA', 'es-MX']]]));

		$asset = new UploadedDigitalAsset('Banner', 'image/png', 'token123');
		$asset->setAccessSites([$site1, $site2]);

		$resolver = new TargetLocaleResolver();
		$locales = $resolver->resolve($asset, new DamEnrichmentConfig(maxLocalesPerRun: 2));

		self::assertSame(['en-CA', 'fr-CA'], $locales);
	}

	public function testFallsBackToApplicationAndThenEnglish(): void
	{
		$asset = new UploadedDigitalAsset('Doc', 'application/pdf', 'token123');
		$app = new Application();
		$app->setConfiguration(new Configuration(['locales' => ['default' => 'de-DE', 'content' => ['de-DE']]]));

		$resolver = new TargetLocaleResolver();
		self::assertSame(['de-DE'], $resolver->resolve($asset, new DamEnrichmentConfig(), $app));
		self::assertSame(['en'], $resolver->resolve($asset, new DamEnrichmentConfig(), null));
	}

	public function testUsesExplicitOverridesWhenConfigured(): void
	{
		$site = new Site();
		$site->setConfiguration(new Configuration(['locales' => ['content' => ['en-US']]]));

		$asset = new UploadedDigitalAsset('Hero', 'image/jpeg', 'token123');
		$asset->setAccessSites([$site]);

		$config = new DamEnrichmentConfig(localeOverrides: ['ja-JP', 'ko-KR']);
		$resolver = new TargetLocaleResolver();

		self::assertSame(['ja-JP', 'ko-KR'], $resolver->resolve($asset, $config));
	}
}
