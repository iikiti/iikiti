<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Web;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Compliance\ToneConsistencyAnalyzerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\FrontendConfigContributorInterface;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;
use iikiti\Extension\ContentHealth\Service\BrandLint\BrandComplianceLinterService;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;

final readonly class ContentHealthFrontendConfigContributor implements FrontendConfigContributorInterface
{
	private const MAX_HYDRATED_GLOSSARY = 200;
	private const MAX_HYDRATED_REG_RULES = 100;

	/** @var list<string> */
	private const OVERRIDE_ROLES = ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	public function __construct(
		private PluginActivationChecker $activationChecker,
		private ContentHealthSettings $settings,
		private EntityManagerInterface $entityManager,
		private BrandComplianceLinterService $linter,
		private SiteAccessPolicy $siteAccessPolicy,
		private ?ToneConsistencyAnalyzerInterface $toneAnalyzer = null,
	) {
	}

	#[\Override]
	public function contributeConfig(int $contextId, string $contextType, User $user, array $settingsContext): array
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return [];
		}
		$site = SiteRegistry::getCurrent();
		if (null === $site->getId()) {
			return [];
		}
		if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return [];
		}

		$siteSettings = $this->settings->forSite($site);
		$reviewState = null;
		if ($contextId > 0) {
			try {
				$state = $this->entityManager->getRepository(ContentHealthReviewState::class)->findOneBy([
					'siteId' => (int) $site->getId(),
					'objectType' => strtolower($contextType),
					'objectId' => $contextId,
				]);
				if ($state instanceof ContentHealthReviewState) {
					$reviewState = $state->toArray();
				}
			} catch (TableNotFoundException) {
				$reviewState = null;
			}
		}

		$siteId = (int) $site->getId();
		$bundle = $this->linter->loadSiteRules($siteId);
		$glossaryAll = $bundle['glossaryTerms'];
		$regRulesAll = $bundle['regulatoryRules'];
		$glossarySlice = array_slice($glossaryAll, 0, self::MAX_HYDRATED_GLOSSARY);
		$regSlice = array_slice($regRulesAll, 0, self::MAX_HYDRATED_REG_RULES);
		$styleGuides = array_map(static fn ($g): array => $g->toArray(), $bundle['styleGuides']);

		return [
			'contentHealth' => [
				'wcagMode' => $siteSettings['wcag_mode'],
				'defaultReviewCadenceDays' => $siteSettings['default_review_cadence_days'],
				'reviewState' => $reviewState,
				'brandCompliance' => [
					'mode' => $siteSettings['brand_lint_mode'],
					'piiEnabled' => $siteSettings['brand_lint_pii_enabled'],
					'piiFlagEmails' => $siteSettings['brand_lint_pii_flag_emails'],
					'piiFlagPhones' => $siteSettings['brand_lint_pii_flag_phones'],
					'allowPiiOverride' => $siteSettings['brand_lint_allow_pii_override'],
					'canOverride' => $this->siteAccessPolicy->canManageSite($user, $site, self::OVERRIDE_ROLES),
					'aiToneAvailable' => $siteSettings['brand_lint_ai_tone_enabled'] && null !== $this->toneAnalyzer && $this->toneAnalyzer->isAvailable($site),
					'styleGuides' => $styleGuides,
					'glossaryTerms' => array_map(static fn ($t): array => $t->toArray(), $glossarySlice),
					'regulatoryRules' => array_map(static fn ($r): array => $r->toArray(), $regSlice),
					'truncated' => count($glossaryAll) > self::MAX_HYDRATED_GLOSSARY || count($regRulesAll) > self::MAX_HYDRATED_REG_RULES,
				],
			],
		];
	}
}
