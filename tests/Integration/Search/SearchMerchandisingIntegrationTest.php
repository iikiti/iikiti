<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Search;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Search\Entity\SearchMerchandisingRule;
use iikiti\CMS\Search\Entity\SearchMerchandisingTarget;
use iikiti\CMS\Search\Entity\SearchSynonym;
use iikiti\CMS\Search\Enum\SearchMerchandisingMatchType;
use iikiti\CMS\Search\Enum\SearchMerchandisingTargetAction;
use iikiti\CMS\Search\Enum\SearchSynonymType;
use iikiti\CMS\Search\Merchandising\SearchMerchandisingCache;
use iikiti\CMS\Search\Repository\SearchMerchandisingRuleRepository;
use iikiti\CMS\Search\Repository\SearchSynonymRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * DB-backed integration tests for Search Query Merchandising repositories,
 * tenant isolation, unique constraints, and in-place target reconciliation.
 */
final class SearchMerchandisingIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	private Connection $conn;

	protected function setUp(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		$this->em = $container->get(EntityManagerInterface::class);
		$this->conn = $this->em->getConnection();
		$this->conn->beginTransaction();
	}

	protected function tearDown(): void
	{
		if ($this->conn->isTransactionActive()) {
			$this->conn->rollBack();
		}
		parent::tearDown();
	}

	public function testRepositoryTenantIsolationAndDisabledFilteringAndPrecedence(): void
	{
		$container = self::getContainer();
		/** @var SearchMerchandisingRuleRepository $ruleRepo */
		$ruleRepo = $container->get(SearchMerchandisingRuleRepository::class);
		/** @var SearchSynonymRepository $synRepo */
		$synRepo = $container->get(SearchSynonymRepository::class);

		// Seed Site 9001 enabled + disabled rules, and Site 9002 enabled rule for same slug.
		$r1 = new SearchMerchandisingRule(9001, 'Site 1 Rule', SearchMerchandisingMatchType::Contains, 'laptop', 'frontend', 10, true);
		$r1Disabled = new SearchMerchandisingRule(9001, 'Site 1 Disabled', SearchMerchandisingMatchType::Contains, 'laptop', 'frontend', 5, false);
		$r2 = new SearchMerchandisingRule(9002, 'Site 2 Rule', SearchMerchandisingMatchType::Contains, 'laptop', 'frontend', 1, true);
		$this->em->persist($r1);
		$this->em->persist($r1Disabled);
		$this->em->persist($r2);

		// Seed global wildcard, site wildcard, site index-specific, other site, and disabled synonyms.
		$sGlobalWild = new SearchSynonym(0, SearchSynonymType::TypoOverride, ['global-wild'], 'laptp', null, true);
		$sSiteIndex = new SearchSynonym(9001, SearchSynonymType::TypoOverride, ['site-index'], 'laptp', 'frontend', true);
		$sSiteWildLater = new SearchSynonym(9001, SearchSynonymType::TypoOverride, ['site-wild-later'], 'laptp', null, true);
		$sOtherSite = new SearchSynonym(9002, SearchSynonymType::TypoOverride, ['other-site'], 'laptp', 'frontend', true);
		$sDisabled = new SearchSynonym(9001, SearchSynonymType::OneWay, ['nope'], 'tablet', 'frontend', false);
		$this->em->persist($sGlobalWild);
		$this->em->persist($sSiteIndex);
		$this->em->persist($sSiteWildLater);
		$this->em->persist($sOtherSite);
		$this->em->persist($sDisabled);
		$this->em->flush();

		$site1Rules = $ruleRepo->findEnabledForSiteAndIndex(9001, 'frontend');
		self::assertSame(['Site 1 Rule'], array_map(static fn (SearchMerchandisingRule $r): string => $r->getName(), $site1Rules));

		$site1Synonyms = $synRepo->findEnabledForSiteAndIndex(9001, 'frontend');
		$terms = array_map(static fn (SearchSynonym $s): string => $s->getTerms()[0], $site1Synonyms);
		self::assertSame(['global-wild', 'site-wild-later', 'site-index'], $terms);
		self::assertNotContains('other-site', $terms);
		self::assertNotContains('nope', $terms);
	}

	public function testInPlaceTargetUpdateDoesNotViolateUniqueConstraint(): void
	{
		$rule = new SearchMerchandisingRule(9001, 'Pin Test', SearchMerchandisingMatchType::Exact, 'sale', 'frontend');
		$target = new SearchMerchandisingTarget($rule, SearchMerchandisingTargetAction::Pin, 'page', 123, 1);
		$rule->addTarget($target);
		$this->em->persist($rule);
		$this->em->flush();

		// Updating the same (rule_id, object_type, object_id) target in-place must succeed cleanly.
		$existing = $rule->getTargets()->first();
		self::assertInstanceOf(SearchMerchandisingTarget::class, $existing);
		$existing->setAction(SearchMerchandisingTargetAction::Boost)->setPosition(null)->setWeight(3.0);
		$this->em->flush();
		$this->em->clear();

		$reloaded = $this->em->find(SearchMerchandisingRule::class, $rule->getId());
		self::assertInstanceOf(SearchMerchandisingRule::class, $reloaded);
		self::assertCount(1, $reloaded->getTargets());
		$reloadedTarget = $reloaded->getTargets()->first();
		self::assertInstanceOf(SearchMerchandisingTarget::class, $reloadedTarget);
		self::assertSame(SearchMerchandisingTargetAction::Boost, $reloadedTarget->getAction());
		self::assertSame(3.0, $reloadedTarget->getWeight());

		// Also verify cache invalidation hook executes cleanly without throwing.
		$cache = self::getContainer()->get(SearchMerchandisingCache::class);
		$cache->invalidateRules();
		$cache->invalidateSynonyms();
	}
}
