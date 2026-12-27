<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ContentHealth;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\ContentHealth\Entity\ContentHealthComplianceOverride;
use iikiti\Extension\ContentHealth\Entity\ContentHealthRegulatoryRule;
use iikiti\Extension\ContentHealth\Publishing\BrandCompliancePrePublishCheck;
use iikiti\Extension\ContentHealth\Service\BrandLint\BrandComplianceLinterService;
use iikiti\Extension\ContentHealth\Service\BrandLint\GlossaryMatcher;
use iikiti\Extension\ContentHealth\Service\BrandLint\PageContentTextExtractor;
use iikiti\Extension\ContentHealth\Service\BrandLint\PiiDetector;
use iikiti\Extension\ContentHealth\Service\BrandLint\RegulatoryClaimChecker;
use iikiti\Extension\ContentHealth\Service\BrandLint\ToneHeuristicAnalyzer;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use PHPUnit\Framework\TestCase;

final class BrandCompliancePrePublishCheckTest extends TestCase
{
	public function testStrictModeBlocksOnRegulatoryErrorAndRespectsHashBoundOverride(): void
	{
		$site = $this->createStrictSite(siteId: 10, allowPiiOverride: false);
		$page = $this->createPageWithText('This cures disease guaranteed.');

		$rule = (new ContentHealthRegulatoryRule(10, 'No Cure Claims', ContentHealthRegulatoryRule::KIND_PROHIBITED_CLAIM))
			->setTriggerPhrases(['cures disease'])
			->setSeverity('error');

		$extractor = new PageContentTextExtractor();
		$hash = $extractor->computeContentHash($extractor->extract($page, null, true));

		// Case 1: no active override => blocking error violation
		$checkNoOverride = $this->makeCheck($site, [$rule], []);
		$violations = $checkNoOverride->check($page, $site, null, 'approve');
		self::assertNotEmpty($violations);
		self::assertTrue($violations[0]->isBlocking());

		// Case 2: active hash-bound override covers the exact rule code => downgraded to warning
		$override = new ContentHealthComplianceOverride(
			siteId: 10,
			objectType: 'page',
			objectId: 99,
			contentLocale: '',
			contentHash: $hash,
			overriddenCodes: [$violations[0]->code],
			reason: 'Approved by legal counsel for historical citation.',
			grantedByUserId: 1,
			expiresAt: (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+24 hours'),
		);
		$checkWithOverride = $this->makeCheck($site, [$rule], [$override]);
		$afterOverride = $checkWithOverride->check($page, $site, null, 'approve');
		self::assertNotEmpty($afterOverride);
		self::assertFalse($afterOverride[0]->isBlocking());
	}

	public function testPiiErrorCannotBeOverriddenByDefault(): void
	{
		$site = $this->createStrictSite(siteId: 10, allowPiiOverride: false);
		$page = $this->createPageWithText('SSN 123-45-6789');

		$extractor = new PageContentTextExtractor();
		$hash = $extractor->computeContentHash($extractor->extract($page, null, true));

		$override = new ContentHealthComplianceOverride(
			siteId: 10,
			objectType: 'page',
			objectId: 99,
			contentLocale: '',
			contentHash: $hash,
			overriddenCodes: ['pii_ssn'],
			reason: 'Attempted override for SSN finding.',
			grantedByUserId: 1,
			expiresAt: (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+24 hours'),
		);

		$check = $this->makeCheck($site, [], [$override]);
		$violations = $check->check($page, $site, null, 'publish_now');

		self::assertCount(1, $violations);
		self::assertSame('pii_ssn', $violations[0]->code);
		self::assertTrue($violations[0]->isBlocking());
	}

	private function createStrictSite(int $siteId, bool $allowPiiOverride): Site
	{
		$site = new Site();
		$ref = new \ReflectionProperty($site, 'id');
		$ref->setValue($site, $siteId);
		$site->getConfiguration()->setPluginConfiguration(ContentHealthSettings::PLUGIN_SLUG, [
			'brandLintMode' => 'strict',
			'brandLintPiiEnabled' => true,
			'brandLintAllowPiiOverride' => $allowPiiOverride,
		]);

		return $site;
	}

	private function createPageWithText(string $text): Page
	{
		$page = new Page();
		$ref = new \ReflectionProperty($page, 'id');
		$ref->setValue($page, 99);
		$prop = new \iikiti\CMS\Entity\ObjectProperty();
		$prop->setName('dynamic_blocks_draft');
		$prop->setValue([
			'main' => [['id' => 'blk_1', 'type' => 'text', 'content' => ['content' => '<p>'.$text.'</p>'], 'children' => []]],
		]);
		$page->getProperties()->set('dynamic_blocks_draft', $prop);

		return $page;
	}

	/**
	 * @param list<ContentHealthRegulatoryRule>     $rules
	 * @param list<ContentHealthComplianceOverride> $overrides
	 */
	private function makeCheck(Site $site, array $rules, array $overrides): BrandCompliancePrePublishCheck
	{
		$pluginRegistry = new \iikiti\CMS\Plugin\PluginRegistry();
		$pluginRegistry->add(new \iikiti\CMS\Plugin\PluginManifest(
			'Content Health',
			ContentHealthSettings::PLUGIN_SLUG,
			'iikiti\\Extension\\ContentHealth',
			'iikiti\\Extension\\ContentHealth\\ContentHealthBundle',
			'1.0.0',
			'^1.0',
			activationMode: \iikiti\CMS\Plugin\PluginManifest::ACTIVATION_DEFAULT_ON,
		));
		$activation = new PluginActivationChecker($pluginRegistry, self::createStub(\iikiti\CMS\Registry\SiteRegistry::class));

		$em = self::createStub(EntityManagerInterface::class);
		$emptyRepo = self::createStub(EntityRepository::class);
		$emptyRepo->method('findBy')->willReturn([]);

		$regRepo = self::createStub(EntityRepository::class);
		$regRepo->method('findBy')->willReturn($rules);

		$query = self::createStub(Query::class);
		$query->method('getResult')->willReturn($overrides);

		$qb = self::createStub(QueryBuilder::class);
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('setParameter')->willReturnSelf();
		$qb->method('getQuery')->willReturn($query);

		$overrideRepo = self::createStub(EntityRepository::class);
		$overrideRepo->method('createQueryBuilder')->willReturn($qb);

		$em->method('getRepository')->willReturnCallback(static fn (string $class) => match ($class) {
			ContentHealthRegulatoryRule::class => $regRepo,
			ContentHealthComplianceOverride::class => $overrideRepo,
			default => $emptyRepo,
		});

		$settings = new ContentHealthSettings();
		$linter = new BrandComplianceLinterService(
			$em,
			$settings,
			new PageContentTextExtractor(),
			new PiiDetector(),
			new GlossaryMatcher(),
			new RegulatoryClaimChecker(),
			new ToneHeuristicAnalyzer(),
		);

		return new BrandCompliancePrePublishCheck($activation, $settings, $linter, $em);
	}
}
