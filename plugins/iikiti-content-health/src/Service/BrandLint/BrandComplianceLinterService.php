<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\BrandLint;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Compliance\ContentTextExtractorInterface;
use iikiti\CMS\Content\Compliance\ContentTextSegment;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\ContentHealth\Dto\BrandLintFinding;
use iikiti\Extension\ContentHealth\Dto\BrandLintReport;
use iikiti\Extension\ContentHealth\Entity\ContentHealthGlossaryTerm;
use iikiti\Extension\ContentHealth\Entity\ContentHealthRegulatoryRule;
use iikiti\Extension\ContentHealth\Entity\ContentHealthStyleGuide;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Coordinates deterministic brand voice, terminology glossary, regulatory claim,
 * and PII checks across Pages and extensible ContentTextExtractorInterface targets.
 */
final class BrandComplianceLinterService implements ResetInterface
{
	/** @var array<int, array{styleGuides: list<ContentHealthStyleGuide>, glossaryTerms: list<ContentHealthGlossaryTerm>, regulatoryRules: list<ContentHealthRegulatoryRule>}> */
	private array $siteRuleCache = [];

	/**
	 * @param iterable<ContentTextExtractorInterface> $extractors
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ContentHealthSettings $settings,
		private readonly PageContentTextExtractor $pageExtractor,
		private readonly PiiDetector $piiDetector,
		private readonly GlossaryMatcher $glossaryMatcher,
		private readonly RegulatoryClaimChecker $regulatoryChecker,
		private readonly ToneHeuristicAnalyzer $toneAnalyzer,
		#[AutowireIterator('iikiti.content.text_extractor')]
		private readonly iterable $extractors = [],
		private readonly ?ProfilerTimer $profiler = null,
	) {
	}

	#[\Override]
	public function reset(): void
	{
		$this->siteRuleCache = [];
	}

	public function invalidateSiteCache(int $siteId): void
	{
		unset($this->siteRuleCache[$siteId]);
	}

	public function lintObject(
		DbObject $object,
		Site $site,
		?string $locale = null,
		bool $draft = true,
	): BrandLintReport {
		$segments = $this->extractSegments($object, $locale, $draft);
		$contentType = strtolower((new \ReflectionClass($object))->getShortName());
		$path = $object instanceof Page ? $object->getPagePath() : null;

		return $this->lintSegments($segments, $site, $contentType, $locale, $path);
	}

	/**
	 * @param array<string, mixed> $tree
	 */
	public function lintTree(
		array $tree,
		Site $site,
		?string $title = null,
		string $contentType = 'page',
		?string $locale = null,
		?string $path = null,
	): BrandLintReport {
		$segments = $this->pageExtractor->extractFromTree($tree, $title);

		return $this->lintSegments($segments, $site, $contentType, $locale, $path);
	}

	/**
	 * @param list<ContentTextSegment> $segments
	 */
	public function lintSegments(
		array $segments,
		Site $site,
		string $contentType = 'page',
		?string $locale = null,
		?string $path = null,
	): BrandLintReport {
		$run = function () use ($segments, $site, $contentType, $locale, $path): BrandLintReport {
			$normalizedLocale = ContentHealthStyleGuide::normalizeLocale($locale);
			$contentHash = $this->pageExtractor->computeContentHash($segments);
			$siteSettings = $this->settings->forSite($site);

			if ('off' === $siteSettings['brand_lint_mode']) {
				return BrandLintReport::fromFindings([], $contentHash, $normalizedLocale);
			}

			$siteId = (int) ($site->getId() ?? 0);
			$bundle = $this->loadSiteRules($siteId);
			$styleGuide = $this->resolveStyleGuide($bundle['styleGuides'], $normalizedLocale);
			$glossaryTerms = $this->filterByLocale($bundle['glossaryTerms'], $normalizedLocale);

			$findings = [];

			// 1. PII & secrets (always checked when enabled)
			if ($siteSettings['brand_lint_pii_enabled']) {
				foreach ($this->piiDetector->analyze(
					$segments,
					$siteSettings['brand_lint_pii_flag_emails'],
					$siteSettings['brand_lint_pii_flag_phones'],
				) as $f) {
					$findings[] = $f;
				}
			}

			// 2. Terminology glossary
			foreach ($this->glossaryMatcher->analyze($segments, $glossaryTerms) as $f) {
				$findings[] = $f;
			}

			// 3. Regulatory claims & required disclaimers
			foreach ($this->regulatoryChecker->analyze(
				$segments,
				$bundle['regulatoryRules'],
				$contentType,
				$path,
				$normalizedLocale,
			) as $f) {
				$findings[] = $f;
			}

			// 4. Deterministic tone & readability heuristics
			$allowedAcronyms = [];
			foreach ($glossaryTerms as $term) {
				if (ContentHealthGlossaryTerm::RULE_PREFERRED === $term->getRuleType() && 1 === preg_match('/^[A-Z]{2,}$/', $term->getPhrase())) {
					$allowedAcronyms[] = $term->getPhrase();
				} elseif (null !== $term->getPreferredReplacement() && 1 === preg_match('/^[A-Z]{2,}$/', $term->getPreferredReplacement())) {
					$allowedAcronyms[] = $term->getPreferredReplacement();
				}
			}
			foreach ($this->toneAnalyzer->analyze($segments, $styleGuide, $allowedAcronyms) as $f) {
				$findings[] = $f;
			}

			return BrandLintReport::fromFindings($findings, $contentHash, $normalizedLocale);
		};

		if (null !== $this->profiler) {
			return $this->profiler->measure('iikiti.content_health.brand_lint', $run, 'content_health');
		}

		return $run();
	}

	/**
	 * @return list<ContentTextSegment>
	 */
	public function extractSegments(DbObject $object, ?string $locale = null, bool $draft = true): array
	{
		foreach ($this->extractors as $extractor) {
			if ($extractor->supports($object)) {
				return $extractor->extract($object, $locale, $draft);
			}
		}

		if ($this->pageExtractor->supports($object)) {
			return $this->pageExtractor->extract($object, $locale, $draft);
		}

		return [];
	}

	/**
	 * @return array{
	 *     styleGuides: list<ContentHealthStyleGuide>,
	 *     glossaryTerms: list<ContentHealthGlossaryTerm>,
	 *     regulatoryRules: list<ContentHealthRegulatoryRule>
	 * }
	 */
	public function loadSiteRules(int $siteId): array
	{
		if ($siteId <= 0) {
			return ['styleGuides' => [], 'glossaryTerms' => [], 'regulatoryRules' => []];
		}

		if (isset($this->siteRuleCache[$siteId])) {
			return $this->siteRuleCache[$siteId];
		}

		try {
			/** @var list<ContentHealthStyleGuide> $guides */
			$guides = $this->entityManager->getRepository(ContentHealthStyleGuide::class)->findBy([
				'siteId' => $siteId,
				'enabled' => true,
			]);
			/** @var list<ContentHealthGlossaryTerm> $terms */
			$terms = $this->entityManager->getRepository(ContentHealthGlossaryTerm::class)->findBy(
				['siteId' => $siteId, 'enabled' => true],
				['id' => 'ASC'],
			);
			/** @var list<ContentHealthRegulatoryRule> $regRules */
			$regRules = $this->entityManager->getRepository(ContentHealthRegulatoryRule::class)->findBy(
				['siteId' => $siteId, 'enabled' => true],
				['priority' => 'ASC', 'id' => 'ASC'],
			);
		} catch (TableNotFoundException) {
			$guides = [];
			$terms = [];
			$regRules = [];
		}

		$this->siteRuleCache[$siteId] = [
			'styleGuides' => $guides,
			'glossaryTerms' => $terms,
			'regulatoryRules' => $regRules,
		];

		return $this->siteRuleCache[$siteId];
	}

	/**
	 * @param list<ContentHealthStyleGuide> $guides
	 */
	public function resolveStyleGuide(array $guides, string $locale): ?ContentHealthStyleGuide
	{
		$default = null;
		foreach ($guides as $guide) {
			if ('' !== $locale && $guide->getLocale() === $locale) {
				return $guide;
			}
			if ('' === $guide->getLocale()) {
				$default = $guide;
			}
		}

		return $default;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function buildStyleGuideContext(Site $site, ?string $locale = null): array
	{
		$normalizedLocale = ContentHealthStyleGuide::normalizeLocale($locale);
		$bundle = $this->loadSiteRules((int) ($site->getId() ?? 0));
		$guide = $this->resolveStyleGuide($bundle['styleGuides'], $normalizedLocale);
		if (null === $guide) {
			return [
				'formality' => ContentHealthStyleGuide::FORMALITY_NEUTRAL,
				'brandVoiceSummary' => '',
				'targetAudience' => '',
				'toneTraits' => [],
				'dosList' => [],
				'dontsList' => [],
			];
		}

		return [
			'formality' => $guide->getFormality(),
			'brandVoiceSummary' => $this->piiDetector->redact($guide->getBrandVoiceSummary()),
			'targetAudience' => $this->piiDetector->redact($guide->getTargetAudience()),
			'toneTraits' => array_map(fn (string $t): string => $this->piiDetector->redact($t), $guide->getToneTraits()),
			'dosList' => array_map(fn (string $d): string => $this->piiDetector->redact($d), $guide->getDosList()),
			'dontsList' => array_map(fn (string $d): string => $this->piiDetector->redact($d), $guide->getDontsList()),
		];
	}

	/**
	 * @param list<ContentHealthGlossaryTerm> $terms
	 *
	 * @return list<ContentHealthGlossaryTerm>
	 */
	private function filterByLocale(array $terms, string $locale): array
	{
		$out = [];
		foreach ($terms as $term) {
			if ('' === $term->getLocale() || ('' !== $locale && $term->getLocale() === $locale)) {
				$out[] = $term;
			}
		}

		return $out;
	}
}
