<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Publishing;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PrePublishCheckInterface;
use iikiti\CMS\Content\Publishing\PrePublishCheckViolation;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\ContentHealth\Dto\BrandLintFinding;
use iikiti\Extension\ContentHealth\Entity\ContentHealthComplianceOverride;
use iikiti\Extension\ContentHealth\Pipeline\ContentHealthBrandPipelineProvider;
use iikiti\Extension\ContentHealth\Service\BrandLint\BrandComplianceLinterService;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;

/**
 * Enforces deterministic brand voice, terminology glossary, regulatory claim,
 * and PII checks server-side across `PrePublishCheckRunner::GATED_TRANSITIONS`
 * (including `approve` [`in_review -> approved`], `publish_now`, `schedule`,
 * `reschedule`, and `publish_scheduled`) when `brandLintMode = strict`.
 */
final readonly class BrandCompliancePrePublishCheck implements PrePublishCheckInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private ContentHealthSettings $settings,
		private BrandComplianceLinterService $linter,
		private EntityManagerInterface $entityManager,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	#[\Override]
	public function check(
		DbObject $object,
		?Site $site,
		?User $actor,
		string $transition,
		array $context = [],
	): array {
		$resolvedSite = $site;
		if (null === $resolvedSite && SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$resolvedSite = SiteRegistry::getCurrent();
		}
		if (!$resolvedSite instanceof Site || null === $resolvedSite->getId()) {
			return [];
		}
		if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $resolvedSite)) {
			return [];
		}

		$siteSettings = $this->settings->forSite($resolvedSite);
		if ('strict' !== $siteSettings['brand_lint_mode']) {
			return [];
		}

		$locale = is_string($context['content_locale'] ?? null) && '' !== trim($context['content_locale']) ?
			trim($context['content_locale']) :
			null;

		$report = $this->linter->lintObject($object, $resolvedSite, $locale, draft: true);
		if ([] === $report->findings) {
			return [];
		}

		$siteId = (int) $resolvedSite->getId();
		$objectType = strtolower((new \ReflectionClass($object))->getShortName());
		$objectId = (int) ($object->getId() ?? 0);

		$overriddenCodes = $this->loadActiveOverrideCodes($siteId, $objectType, $objectId, $report->contentHash, $report->locale);
		$allowPiiOverride = $siteSettings['brand_lint_allow_pii_override'];

		$violations = [];
		$blockingCodes = [];
		$blockingCategories = [];

		foreach ($report->findings as $finding) {
			$severity = $finding->severity;
			if ($finding->isError()) {
				$isPii = BrandLintFinding::CATEGORY_PII === $finding->category;
				$canOverride = (!$isPii || $allowPiiOverride) && in_array($finding->code, $overriddenCodes, true);
				if ($canOverride) {
					$severity = PrePublishCheckViolation::SEVERITY_WARNING;
				} else {
					$blockingCodes[] = $finding->code;
					$blockingCategories[$finding->category] = true;
				}
			}

			$violations[] = new PrePublishCheckViolation(
				code: $finding->code,
				severity: $severity,
				message: $finding->message,
				blockId: $finding->blockId,
				criterion: $finding->criterion,
			);
		}

		if ([] !== $blockingCodes && null !== $this->pipelineDispatcher) {
			$this->pipelineDispatcher->dispatch(
				$siteId,
				ContentHealthBrandPipelineProvider::TRIGGER_BRAND_LINT_BLOCKED,
				[
					'site_id' => $siteId,
					'object_type' => $objectType,
					'object_id' => $objectId,
					'transition' => $transition,
					'error_count' => count($blockingCodes),
					'warning_count' => $report->warningCount,
					'categories' => array_keys($blockingCategories),
					'codes' => array_values(array_unique($blockingCodes)),
				],
			);
		}

		return $violations;
	}

	/**
	 * @return list<string>
	 */
	private function loadActiveOverrideCodes(int $siteId, string $objectType, int $objectId, string $contentHash, string $contentLocale): array
	{
		if ($siteId <= 0 || $objectId <= 0 || '' === $contentHash) {
			return [];
		}

		try {
			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$overrides = $this->entityManager->getRepository(ContentHealthComplianceOverride::class)->createQueryBuilder('o')
				->where('o.siteId = :siteId')
				->andWhere('o.objectType = :objectType')
				->andWhere('o.objectId = :objectId')
				->andWhere('o.contentLocale = :contentLocale')
				->andWhere('o.contentHash = :contentHash')
				->andWhere('o.expiresAt > :now')
				->setParameter('siteId', $siteId)
				->setParameter('objectType', $objectType)
				->setParameter('objectId', $objectId)
				->setParameter('contentLocale', $contentLocale)
				->setParameter('contentHash', $contentHash)
				->setParameter('now', $now)
				->getQuery()
				->getResult();
		} catch (TableNotFoundException) {
			return [];
		}

		$codes = [];
		foreach ($overrides as $override) {
			foreach ($override->getOverriddenCodes() as $code) {
				$codes[$code] = $code;
			}
		}

		return array_values($codes);
	}
}
