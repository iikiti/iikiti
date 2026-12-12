<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\DesignTokens;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\CMS\Repository\Object\SiteGroupRepository;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Repository\DesignTokenSetRepository;
use iikiti\Extension\DesignTokens\Service\DesignTokenResolver;
use PHPUnit\Framework\TestCase;

final class DesignTokenResolverTest extends TestCase
{
	public function testDeepMergesDefaultsSiteGroupsByPriorityAndSiteOverrides(): void
	{
		$site = new Site();
		new \ReflectionProperty($site, 'id')->setValue($site, 10);

		$groupA = new SiteGroup();
		new \ReflectionProperty($groupA, 'id')->setValue($groupA, 1);
		$groupA->setName('base')->setLabel('Base Brand')->setSiteIds([10]);

		$groupB = new SiteGroup();
		new \ReflectionProperty($groupB, 'id')->setValue($groupB, 2);
		$groupB->setName('regional')->setLabel('Regional')->setSiteIds([10]);

		$setGroupA = new DesignTokenSet();
		new \ReflectionProperty($setGroupA, 'id')->setValue($setGroupA, 101);
		$setGroupA->setScopeType(DesignTokenSet::SCOPE_SITE_GROUP)->setScopeId(1)->setPriority(10)->setEnforceWcagAa(true);
		$setGroupA->setSettingsPayload([
			'tokens' => [
				'palettes' => ['brand' => ['600' => '#112233']],
				'semantic' => ['light' => ['accent' => '{palette.brand.600}', 'bg' => '#fafafa']],
			],
			'font_faces' => [],
		]);

		$setGroupB = new DesignTokenSet();
		new \ReflectionProperty($setGroupB, 'id')->setValue($setGroupB, 102);
		$setGroupB->setScopeType(DesignTokenSet::SCOPE_SITE_GROUP)->setScopeId(2)->setPriority(20);
		$setGroupB->setSettingsPayload([
			'tokens' => [
				'semantic' => ['light' => ['bg' => '#f0f0f0']],
			],
			'font_faces' => [],
		]);

		$setSite = new DesignTokenSet();
		new \ReflectionProperty($setSite, 'id')->setValue($setSite, 103);
		$setSite->setScopeType(DesignTokenSet::SCOPE_SITE)->setScopeId(10);
		$setSite->setSettingsPayload([
			'tokens' => [
				'semantic' => ['light' => ['text' => '#101010']],
			],
			'font_faces' => [],
		]);

		$tokenRepo = self::createStub(DesignTokenSetRepository::class);
		$tokenRepo->method('findAllActive')->willReturn([$setGroupB, $setSite, $setGroupA]);

		$groupRepo = self::createStub(SiteGroupRepository::class);
		$groupRepo->method('findBy')->willReturn([$groupA, $groupB]);

		$resolver = new DesignTokenResolver($tokenRepo, $groupRepo);
		$resolved = $resolver->resolveForSite($site);

		self::assertTrue($resolved->hasCustomOverrides);
		self::assertTrue($resolved->enforceWcagAa, 'Parent SiteGroup enforceWcagAa must propagate.');
		self::assertSame('#112233', $resolved->tokens['semantic']['light']['accent']);
		self::assertSame('#f0f0f0', $resolved->tokens['semantic']['light']['bg']);
		self::assertSame('#101010', $resolved->tokens['semantic']['light']['text']);
		self::assertSame('site:10', $resolved->provenance['semantic.light.text']);
		self::assertSame('site_group:2:Regional', $resolved->provenance['semantic.light.bg']);
		self::assertSame('site_group:1:Base Brand', $resolved->provenance['semantic.light.accent']);
	}

	public function testDanglingPaletteRefThrowsWhenStrictAndFallsBackWhenNonStrict(): void
	{
		$site = new Site();
		new \ReflectionProperty($site, 'id')->setValue($site, 10);

		$setSite = new DesignTokenSet();
		$setSite->setScopeType(DesignTokenSet::SCOPE_SITE)->setScopeId(10);
		$setSite->setSettingsPayload([
			'tokens' => ['semantic' => ['light' => ['accent' => '{palette.missing.600}']]],
			'font_faces' => [],
		]);

		$tokenRepo = self::createStub(DesignTokenSetRepository::class);
		$tokenRepo->method('findAllActive')->willReturn([$setSite]);
		$groupRepo = self::createStub(SiteGroupRepository::class);
		$groupRepo->method('findBy')->willReturn([]);

		$resolver = new DesignTokenResolver($tokenRepo, $groupRepo);

		$nonStrict = $resolver->resolveForSite($site, strictPaletteRefs: false);
		self::assertSame('#165b4a', $nonStrict->tokens['semantic']['light']['accent']);

		$this->expectException(\InvalidArgumentException::class);
		$resolver->resolveForSite($site, strictPaletteRefs: true);
	}
}
