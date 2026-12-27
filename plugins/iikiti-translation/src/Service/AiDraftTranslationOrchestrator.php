<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Service;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Translation\AiTranslationProviderInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Value\LocaleTag;

/**
 * Orchestrates AI-assisted draft translation:
 *  - Fail-closed on intranet sites or unavailable AI provider.
 *  - Batch-loads exact TM hits and glossary terms (prevents N+1 queries).
 *  - Short-circuits exact 100% TM matches locally before calling the LLM.
 *  - Writes strictly to target-locale draft storage (never live).
 *  - Optionally routes into editorial review (`submit_for_review`).
 */
final readonly class AiDraftTranslationOrchestrator
{
	public function __construct(
		private TranslatableTargetRegistry $targetRegistry,
		private TranslationDriftService $driftService,
		private TranslationMemoryService $memoryService,
		private GlossaryService $glossaryService,
		private ?AiTranslationProviderInterface $aiProvider = null,
		private ?ContentPublishingManager $publishingManager = null,
		private ?AuditRecorder $auditRecorder = null,
		private ?ProfilerTimer $profiler = null,
	) {
	}

	public function isAvailable(Site $site): bool
	{
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return false;
		}

		return null !== $this->aiProvider && $this->aiProvider->isAvailable($site);
	}

	/**
	 * @param list<string>|null $unitIds Filter to specific units (null = untranslated/all missing units)
	 *
	 * @return array{
	 *     ok: bool,
	 *     tmApplied: int,
	 *     aiTranslated: int,
	 *     totalApplied: int,
	 *     submittedForReview: bool,
	 *     warnings: list<string>,
	 *     error: ?string,
	 * }
	 */
	public function translateObject(
		Site $site,
		string $objectType,
		DbObject $object,
		string $sourceLocale,
		string $targetLocale,
		User $actor,
		?array $unitIds = null,
		bool $submitForReview = true,
		bool $overwriteExisting = false,
		string $actorType = 'user',
	): array {
		$fn = fn (): array => $this->doTranslateObject($site, $objectType, $object, $sourceLocale, $targetLocale, $actor, $unitIds, $submitForReview, $overwriteExisting, $actorType);

		return null !== $this->profiler ?
			$this->profiler->measure('iikiti.translation.ai_draft', $fn, 'translation') :
			$fn();
	}

	/**
	 * @param list<string>|null $unitIds
	 *
	 * @return array{
	 *     ok: bool,
	 *     tmApplied: int,
	 *     aiTranslated: int,
	 *     totalApplied: int,
	 *     submittedForReview: bool,
	 *     warnings: list<string>,
	 *     error: ?string,
	 * }
	 */
	private function doTranslateObject(
		Site $site,
		string $objectType,
		DbObject $object,
		string $sourceLocale,
		string $targetLocale,
		User $actor,
		?array $unitIds,
		bool $submitForReview,
		bool $overwriteExisting,
		string $actorType,
	): array {
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return [
				'ok' => false,
				'tmApplied' => 0,
				'aiTranslated' => 0,
				'totalApplied' => 0,
				'submittedForReview' => false,
				'warnings' => [],
				'error' => 'AI draft translation is disabled on intranet sites.',
			];
		}

		if (null === $this->aiProvider || !$this->aiProvider->isAvailable($site)) {
			return [
				'ok' => false,
				'tmApplied' => 0,
				'aiTranslated' => 0,
				'totalApplied' => 0,
				'submittedForReview' => false,
				'warnings' => [],
				'error' => 'AI translation provider is unavailable. Enable iikiti-ai-authoring and configure a JSON-capable provider.',
			];
		}

		$provider = $this->targetRegistry->get($objectType);
		if (null === $provider) {
			return [
				'ok' => false,
				'tmApplied' => 0,
				'aiTranslated' => 0,
				'totalApplied' => 0,
				'submittedForReview' => false,
				'warnings' => [],
				'error' => sprintf('Unsupported translatable object type "%s".', $objectType),
			];
		}

		$srcTag = LocaleTag::fromString($sourceLocale)->getTag();
		$trgTag = LocaleTag::fromString($targetLocale)->getTag();
		$units = $provider->extractUnits($object, $srcTag, $trgTag, preferDraft: false);

		$selectedSet = null !== $unitIds ? array_fill_keys($unitIds, true) : null;
		$candidates = [];
		foreach ($units as $unit) {
			if (null !== $selectedSet && !isset($selectedSet[$unit->unitId])) {
				continue;
			}
			if (!$overwriteExisting && null === $selectedSet && null !== $unit->targetText && '' !== trim($unit->targetText)) {
				continue;
			}
			$candidates[] = $unit;
		}

		if ([] === $candidates) {
			return [
				'ok' => true,
				'tmApplied' => 0,
				'aiTranslated' => 0,
				'totalApplied' => 0,
				'submittedForReview' => false,
				'warnings' => ['No untranslated units matched the request.'],
				'error' => null,
			];
		}

		$siteId = (int) ($site->getId() ?? 0);
		$exactBatch = $this->memoryService->lookupBatchExact(
			$site,
			$srcTag,
			$trgTag,
			array_map(static fn ($u): string => $u->sourceText, $candidates),
		);
		$glossaryTerms = $this->glossaryService->listTerms($siteId, $srcTag, $trgTag, includeGlobal: true);

		$finalTranslations = [];
		$tmApplied = 0;
		$llmSegments = [];
		$glossaryMap = [];
		$tmHintMap = [];

		foreach ($candidates as $unit) {
			$hash = TranslationMemoryService::hashSource($unit->sourceText);
			if (isset($exactBatch[$hash])) {
				$finalTranslations[$unit->unitId] = $exactBatch[$hash]['targetText'];
				++$tmApplied;
				continue;
			}

			$fuzzyMatches = $this->memoryService->lookup($site, $srcTag, $trgTag, $unit->sourceText, minSimilarity: 0.72, limit: 3);
			foreach ($fuzzyMatches as $match) {
				$tmHintMap[$match['sourceText']] = [
					'sourceText' => $match['sourceText'],
					'targetText' => $match['targetText'],
					'similarity' => $match['similarity'],
				];
			}

			foreach (GlossaryService::matchTermsInMemory($glossaryTerms, $unit->sourceText) as $term) {
				$glossaryMap[$term['sourceTerm']] = [
					'sourceTerm' => $term['sourceTerm'],
					'targetTerm' => $term['targetTerm'],
					'doNotTranslate' => $term['doNotTranslate'],
				];
			}

			$llmSegments[] = [
				'id' => $unit->unitId,
				'text' => $unit->sourceText,
				'isHtml' => $unit->isHtml,
			];
		}

		$aiTranslated = 0;
		if ([] !== $llmSegments) {
			$aiResults = $this->aiProvider->translateSegments(
				$site,
				$srcTag,
				$trgTag,
				$llmSegments,
				array_values($glossaryMap),
				array_values($tmHintMap),
				$actor,
			);
			foreach ($aiResults as $unitId => $text) {
				if ('' !== trim($text)) {
					$finalTranslations[$unitId] = $text;
					++$aiTranslated;
				}
			}
		}

		if ([] === $finalTranslations) {
			return [
				'ok' => false,
				'tmApplied' => 0,
				'aiTranslated' => 0,
				'totalApplied' => 0,
				'submittedForReview' => false,
				'warnings' => [],
				'error' => 'No translations were returned by the AI provider.',
			];
		}

		// Strictly draft-only write (never live).
		$applyResult = $provider->applyTranslations($object, $trgTag, $finalTranslations, $actor, publish: false);
		if (!$applyResult->ok) {
			return [
				'ok' => false,
				'tmApplied' => $tmApplied,
				'aiTranslated' => $aiTranslated,
				'totalApplied' => 0,
				'submittedForReview' => false,
				'warnings' => $applyResult->warnings,
				'error' => $applyResult->error,
			];
		}

		$warnings = $applyResult->warnings;
		$submitted = false;

		if ($submitForReview && null !== $this->publishingManager && null !== $object->getId()) {
			$objectId = (int) $object->getId();
			try {
				$state = $this->publishingManager->getStatus($objectType, $objectId, $actor);
				if ('published' === ($state['place'] ?? null)) {
					if ('system' === $actorType) {
						$this->publishingManager->applySystemTransition($objectType, $objectId, 'start_new_draft', expectedSiteId: $siteId);
					} else {
						$this->publishingManager->applyTransition($objectType, $objectId, 'start_new_draft', [], $actor);
					}
				}
				if ('system' === $actorType) {
					$this->publishingManager->applySystemTransition($objectType, $objectId, 'submit_for_review', expectedSiteId: $siteId);
				} else {
					$this->publishingManager->applyTransition($objectType, $objectId, 'submit_for_review', [], $actor);
				}
				$submitted = true;
			} catch (\Throwable $e) {
				$warnings[] = 'AI draft saved, but could not transition to editorial review: '.$e->getMessage();
			}
		}

		$this->driftService->refreshObjectLocale(
			$site,
			$objectType,
			$object,
			$srcTag,
			$trgTag,
			aiGenerated: $aiTranslated > 0,
			markSyncedToCurrentSource: true,
			isPublished: false,
			inReview: $submitted,
		);

		$this->auditRecorder?->record(
			summary: sprintf(
				'AI draft translation for %s:%d (%s -> %s): %d TM + %d AI units.',
				$objectType,
				(int) ($object->getId() ?? 0),
				$srcTag,
				$trgTag,
				$tmApplied,
				$aiTranslated,
			),
			action: 'translation_ai_draft',
			objectType: $objectType,
			objectId: (int) ($object->getId() ?? 0),
			siteId: $siteId,
			actorType: $actorType,
			details: [
				'sourceLocale' => $srcTag,
				'targetLocale' => $trgTag,
				'tmApplied' => $tmApplied,
				'aiTranslated' => $aiTranslated,
				'submittedForReview' => $submitted,
			],
		);

		return [
			'ok' => true,
			'tmApplied' => $tmApplied,
			'aiTranslated' => $aiTranslated,
			'totalApplied' => $applyResult->appliedUnits,
			'submittedForReview' => $submitted,
			'warnings' => $warnings,
			'error' => null,
		];
	}
}
