<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Service;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Value\LocaleTag;

/**
 * Orchestrates XLIFF 2.1 and JSON export/import with dry-run drift checks,
 * preloaded glossary DNT & placeholder validation (no N+1), draft-only writes,
 * and accurate editorial review routing.
 */
final readonly class TranslationExchangeService
{
	public function __construct(
		private TranslatableTargetRegistry $targetRegistry,
		private TranslationDriftService $driftService,
		private TranslationMemoryService $memoryService,
		private GlossaryService $glossaryService,
		private XliffCodec $xliffCodec,
		private JsonTranslationCodec $jsonCodec,
		private ?ContentPublishingManager $publishingManager = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @param list<array{objectType: string, objectId: int}> $objects
	 *
	 * @return array{format: string, filename: string, contentType: string, content: string, itemCount: int, unitCount: int}
	 */
	public function export(
		Site $site,
		string $sourceLocale,
		string $targetLocale,
		array $objects,
		string $format = 'xliff21',
	): array {
		$siteId = (int) ($site->getId() ?? 0);
		$srcTag = LocaleTag::fromString($sourceLocale)->getTag();
		$trgTag = LocaleTag::fromString($targetLocale)->getTag();
		$bundleItems = [];
		$unitCount = 0;

		foreach ($objects as $ref) {
			$provider = $this->targetRegistry->get($ref['objectType']);
			if (null === $provider) {
				continue;
			}
			$object = $provider->loadObject($siteId, $ref['objectId']);
			if (null === $object) {
				continue;
			}
			$units = $provider->extractUnits($object, $srcTag, $trgTag, preferDraft: false);
			if ([] === $units) {
				continue;
			}
			$sourceHash = TranslationDriftService::computeSourceHash($units);
			$serializedUnits = [];
			foreach ($units as $unit) {
				$serializedUnits[] = [
					'unitId' => $unit->unitId,
					'sourceText' => $unit->sourceText,
					'targetText' => $unit->targetText,
					'isHtml' => $unit->isHtml,
				];
				++$unitCount;
			}
			$bundleItems[] = [
				'objectType' => $ref['objectType'],
				'objectId' => $ref['objectId'],
				'sourceHash' => $sourceHash,
				'units' => $serializedUnits,
			];
		}

		$isJson = 'json' === strtolower($format);
		$content = $isJson ?
			$this->jsonCodec->encode($srcTag, $trgTag, $bundleItems) :
			$this->xliffCodec->encode($srcTag, $trgTag, $bundleItems);
		$filename = sprintf('translations-%s-to-%s.%s', $srcTag, $trgTag, $isJson ? 'json' : 'xlf');

		$this->auditRecorder?->record(
			summary: sprintf('Exported %d translation units (%s -> %s, %s).', $unitCount, $srcTag, $trgTag, $isJson ? 'json' : 'xliff21'),
			action: 'translation_xliff_export',
			objectType: 'translation_exchange',
			siteId: $siteId,
			details: ['format' => $isJson ? 'json' : 'xliff21', 'itemCount' => count($bundleItems), 'unitCount' => $unitCount],
		);

		return [
			'format' => $isJson ? 'json' : 'xliff21',
			'filename' => $filename,
			'contentType' => $isJson ? 'application/json' : 'application/xliff+xml',
			'content' => $content,
			'itemCount' => count($bundleItems),
			'unitCount' => $unitCount,
		];
	}

	/**
	 * @return array{
	 *     dryRun: bool,
	 *     sourceLocale: string,
	 *     targetLocale: string,
	 *     appliedItems: int,
	 *     appliedUnits: int,
	 *     items: list<array<string, mixed>>,
	 * }
	 */
	public function import(
		Site $site,
		string $payload,
		string $format,
		User $actor,
		bool $dryRun = true,
		bool $submitForReview = false,
		bool $updateTm = true,
		string $actorType = 'user',
	): array {
		$siteId = (int) ($site->getId() ?? 0);
		$decoded = 'json' === strtolower($format) ?
			$this->jsonCodec->decode($payload) :
			$this->xliffCodec->decode($payload);

		$srcTag = LocaleTag::fromString($decoded['sourceLocale'])->getTag();
		$trgTag = LocaleTag::fromString($decoded['targetLocale'])->getTag();

		// Preload glossary terms once for the entire import batch (prevents N+1 queries).
		$glossaryTerms = $this->glossaryService->listTerms($siteId, $srcTag, $trgTag, includeGlobal: true);

		$report = [];
		$appliedItems = 0;
		$appliedUnits = 0;

		foreach ($decoded['items'] as $item) {
			$provider = $this->targetRegistry->get($item['objectType']);
			if (null === $provider) {
				$report[] = [
					'objectType' => $item['objectType'],
					'objectId' => $item['objectId'],
					'status' => 'skipped',
					'reason' => 'Unsupported object type.',
				];
				continue;
			}

			$object = $provider->loadObject($siteId, $item['objectId']);
			if (null === $object) {
				$report[] = [
					'objectType' => $item['objectType'],
					'objectId' => $item['objectId'],
					'status' => 'skipped',
					'reason' => 'Object not found in current site.',
				];
				continue;
			}

			$currentUnits = $provider->extractUnits($object, $srcTag, $trgTag, preferDraft: false);
			$currentHash = TranslationDriftService::computeSourceHash($currentUnits);
			$staleSource = '' !== $item['sourceHash'] && $item['sourceHash'] !== $currentHash;

			$warnings = [];
			if ($staleSource) {
				$warnings[] = 'Source content changed since export; review imported draft carefully.';
			}

			$unitMap = [];
			$tmPairs = [];
			foreach ($item['units'] as $u) {
				$srcText = $u['sourceText'];
				$trgText = $u['targetText'];
				if ('' !== $srcText && !TranslationMemoryService::hasPlaceholderParity($srcText, $trgText)) {
					$warnings[] = sprintf('Placeholder mismatch on unit "%s".', $u['unitId']);
				}
				if ('' !== $srcText) {
					$matchedTerms = GlossaryService::matchTermsInMemory($glossaryTerms, $srcText);
					foreach ($this->glossaryService->findDntViolations($matchedTerms, $trgText) as $term) {
						$warnings[] = sprintf('Do-not-translate term "%s" missing in unit "%s".', $term, $u['unitId']);
					}
					$tmPairs[] = [$srcText, $trgText];
				}
				$unitMap[$u['unitId']] = $trgText;
			}

			if ($dryRun) {
				$report[] = [
					'objectType' => $item['objectType'],
					'objectId' => $item['objectId'],
					'status' => 'ready',
					'unitCount' => count($unitMap),
					'staleSource' => $staleSource,
					'warnings' => $warnings,
				];
				continue;
			}

			// Always write strictly to target-locale draft storage (never live).
			$result = $provider->applyTranslations($object, $trgTag, $unitMap, $actor, publish: false);
			if (!$result->ok) {
				$report[] = [
					'objectType' => $item['objectType'],
					'objectId' => $item['objectId'],
					'status' => 'failed',
					'reason' => $result->error ?? 'Apply failed.',
					'warnings' => array_merge($warnings, $result->warnings),
				];
				continue;
			}

			// Transition to editorial review BEFORE setting inReview state so drift reflects actual workflow state.
			$submitted = false;
			if ($submitForReview && null !== $this->publishingManager && null !== $object->getId()) {
				$objectId = (int) $object->getId();
				try {
					$state = $this->publishingManager->getStatus($item['objectType'], $objectId, $actor);
					if ('published' === ($state['place'] ?? null)) {
						if ('system' === $actorType) {
							$this->publishingManager->applySystemTransition($item['objectType'], $objectId, 'start_new_draft', expectedSiteId: $siteId);
						} else {
							$this->publishingManager->applyTransition($item['objectType'], $objectId, 'start_new_draft', [], $actor);
						}
					}
					if ('system' === $actorType) {
						$this->publishingManager->applySystemTransition($item['objectType'], $objectId, 'submit_for_review', expectedSiteId: $siteId);
					} else {
						$this->publishingManager->applyTransition($item['objectType'], $objectId, 'submit_for_review', [], $actor);
					}
					$submitted = true;
				} catch (\Throwable $e) {
					$warnings[] = 'Draft imported, but could not transition to editorial review: '.$e->getMessage();
				}
			}

			$this->driftService->refreshObjectLocale(
				$site,
				$item['objectType'],
				$object,
				$srcTag,
				$trgTag,
				aiGenerated: false,
				markSyncedToCurrentSource: !$staleSource,
				isPublished: false,
				inReview: $submitted,
			);

			if ($updateTm) {
				foreach ($tmPairs as [$srcText, $trgText]) {
					$this->memoryService->upsertEntry($siteId, $srcTag, $trgTag, $srcText, $trgText, 'agency', actor: $actor, recordAudit: false);
				}
			}

			++$appliedItems;
			$appliedUnits += $result->appliedUnits;
			$report[] = [
				'objectType' => $item['objectType'],
				'objectId' => $item['objectId'],
				'status' => 'applied',
				'unitCount' => $result->appliedUnits,
				'staleSource' => $staleSource,
				'submittedForReview' => $submitted,
				'warnings' => array_merge($warnings, $result->warnings),
			];
		}

		if (!$dryRun) {
			$this->auditRecorder?->record(
				summary: sprintf('Imported %d translation units across %d objects (%s -> %s).', $appliedUnits, $appliedItems, $srcTag, $trgTag),
				action: 'translation_xliff_import',
				objectType: 'translation_exchange',
				siteId: $siteId,
				actorType: $actorType,
				details: ['appliedItems' => $appliedItems, 'appliedUnits' => $appliedUnits, 'submitForReview' => $submitForReview],
			);

			$this->pipelineDispatcher?->dispatch(
				$siteId,
				'translation.import_applied',
				[
					'site_id' => $siteId,
					'source_locale' => $srcTag,
					'target_locale' => $trgTag,
					'applied_items' => $appliedItems,
					'applied_units' => $appliedUnits,
				],
			);
		}

		return [
			'dryRun' => $dryRun,
			'sourceLocale' => $srcTag,
			'targetLocale' => $trgTag,
			'appliedItems' => $appliedItems,
			'appliedUnits' => $appliedUnits,
			'items' => $report,
		];
	}
}
