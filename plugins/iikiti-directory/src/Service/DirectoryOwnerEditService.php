<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Cache\Edge\CacheTagInvalidator;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;
use iikiti\CMS\Web\Taxonomy\TaxonomyService;
use iikiti\Extension\Directory\Entity\DirectoryDefinition;
use iikiti\Extension\Directory\Entity\DirectorySubmissionLink;
use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;
use iikiti\Extension\Directory\Repository\DirectorySubmissionLinkRepository;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Applies owner edits under the profile's `edit_policy`:
 * - `draft_only`: Rejects edits (403) once an entry is published, approved, scheduled, or archived.
 * - `remoderate` (default): Never mutates live `ObjectProperty` rows while protected
 *   (`published`, `approved`, `scheduled`). Stages validated edits in
 *   `directory_submission_links.pending_edit_payload` until an editor approves them.
 * - `live_update`: Updates allowlisted fields/geo/taxonomies in place, reindexes, and invalidates caches.
 */
final readonly class DirectoryOwnerEditService
{
	private const PROTECTED_STATES = ['published', 'approved', 'scheduled'];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private CustomContentEntryRepository $entries,
		private ContentTypeDefinitionRepository $contentTypes,
		private CustomContentEntryValidator $validator,
		private TaxonomyService $taxonomyService,
		private DirectorySubmissionLinkRepository $links,
		private DirectoryWorkflowRouter $workflowRouter,
		private DirectoryIndexSynchronizer $indexSynchronizer,
		private CacheTagInvalidator $cacheTagInvalidator,
		private CacheTag $cacheTag,
		private DatabaseCacheManager $cacheManager,
		private AuditRecorder $audit,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * @param array<string,mixed> $patch
	 *
	 * @return array{mode:'applied'|'staged_for_review',entryId:int,publishState:string,message:string}
	 */
	public function applyOwnerEdit(
		DirectorySubmissionProfile $profile,
		int $siteId,
		int $entryId,
		array $patch,
		string $actorType = 'system',
	): array {
		$entry = $this->entries->find($entryId);
		if (!$entry instanceof CustomContentEntry || (int) $entry->getSiteId() !== $siteId) {
			throw new NotFoundHttpException('Directory entry not found.');
		}

		$policy = $profile->getEditPolicy();
		$publishState = $entry->getPublishState() ?? 'draft';
		$isProtected = true === $entry->isPublished() || in_array($publishState, self::PROTECTED_STATES, true);

		if (DirectorySubmissionProfile::EDIT_POLICY_DRAFT_ONLY === $policy && ($isProtected || 'archived' === $publishState)) {
			throw new AccessDeniedHttpException('Published, scheduled, or archived directory entries cannot be edited by their owner.');
		}

		$ct = $this->contentTypes->findBySlugForSite($entry->getContentTypeSlug(), $siteId);
		if (null === $ct) {
			throw new NotFoundHttpException('Content type definition not found.');
		}

		// Restrict editable keys strictly to profile allowlist so owners cannot overwrite moderator-only fields.
		$allowedTargets = $this->allowedFieldTargets($profile);
		$rawPatchValues = is_array($patch['values'] ?? null) ? $patch['values'] : [];
		$filteredPatch = [];
		foreach ($rawPatchValues as $k => $v) {
			if (is_string($k) && in_array($k, $allowedTargets, true)) {
				$filteredPatch[$k] = $v;
			}
		}

		// Extract optional geo coordinates if configured in profile.geoMap.
		$geoMap = $profile->getGeoMap();
		$lat = is_numeric($patch['latitude'] ?? null) ? (float) $patch['latitude'] : null;
		$lng = is_numeric($patch['longitude'] ?? null) ? (float) $patch['longitude'] : null;
		if (null !== $lat && null !== $lng && $lat >= -90.0 && $lat <= 90.0 && $lng >= -180.0 && $lng <= 180.0) {
			$latField = is_string($geoMap['targetLatField'] ?? null) ? trim($geoMap['targetLatField']) : '';
			$lngField = is_string($geoMap['targetLngField'] ?? null) ? trim($geoMap['targetLngField']) : '';
			if ('' !== $latField) {
				$filteredPatch[$latField] = $lat;
			}
			if ('' !== $lngField) {
				$filteredPatch[$lngField] = $lng;
			}
		} else {
			$lat = null;
			$lng = null;
		}

		// Merge existing non-secret properties so partial PATCHes succeed against required-field validation.
		$mergedValues = [];
		foreach ($entry->getProperties() as $prop) {
			if (!$prop->isSecret()) {
				$mergedValues[$prop->getName()] = $prop->getValue();
			}
		}
		foreach ($filteredPatch as $k => $v) {
			$mergedValues[$k] = $v;
		}

		try {
			$cleanMerged = $this->validator->validateAndSanitizeEntryValues($ct, $mergedValues, $siteId);
		} catch (\InvalidArgumentException $e) {
			throw new UnprocessableEntityHttpException($e->getMessage(), $e);
		}

		$cleanDelta = [];
		foreach ($filteredPatch as $k => $_) {
			if (array_key_exists($k, $cleanMerged)) {
				$cleanDelta[$k] = $cleanMerged[$k];
			}
		}

		$cleanTitle = isset($patch['title']) && is_string($patch['title']) && '' !== trim($patch['title']) ?
			mb_substr(trim($patch['title']), 0, 255) :
			null;
		$termIds = isset($patch['termIds']) && is_array($patch['termIds']) ?
			array_values(array_unique(array_filter(array_map('intval', $patch['termIds']), static fn (int $id): bool => $id > 0))) :
			null;

		$link = $this->links->findBySiteAndEntryId($siteId, $entryId);

		// CRITICAL: Never mutate live ObjectProperty rows when remoderate is active on a protected entry.
		if (DirectorySubmissionProfile::EDIT_POLICY_REMODERATE === $policy && $isProtected) {
			if (!$link instanceof DirectorySubmissionLink) {
				$link = new DirectorySubmissionLink($siteId, (int) $profile->getId(), $entryId);
				$this->entityManager->persist($link);
			}
			$link->setPendingEditPayload([
				'title' => $cleanTitle,
				'values' => $cleanDelta,
				'termIds' => $termIds,
				'latitude' => $lat,
				'longitude' => $lng,
			]);
			$this->entityManager->flush();

			$this->audit->record(
				sprintf('Staged owner edits for protected directory entry #%d pending moderation', $entryId),
				'directory_entry_owner_updated',
				'directory_submission_links',
				(int) $link->getId(),
				details: ['entryId' => $entryId, 'mode' => 'staged_for_review', 'publishState' => $publishState],
				siteId: $siteId,
				actorType: $actorType,
			);
			$this->pipelineDispatcher?->dispatch($siteId, 'directory.entry_owner_updated', [
				'siteId' => $siteId,
				'entryId' => $entryId,
				'profileId' => (int) $profile->getId(),
				'mode' => 'staged_for_review',
			]);

			return [
				'mode' => 'staged_for_review',
				'entryId' => $entryId,
				'publishState' => $publishState,
				'message' => 'Your changes have been submitted for editorial review. The currently published listing remains live until approved.',
			];
		}

		$this->applyPatchToEntry($entry, $cleanTitle, $cleanDelta, $termIds);

		if (DirectorySubmissionProfile::EDIT_POLICY_REMODERATE === $policy && 'draft' === $entry->getPublishState()) {
			$state = $this->workflowRouter->routeToReview($siteId, $entryId, 'Owner updated draft directory entry');
			$publishState = $state->getLifecycleState();
		}

		$this->indexSynchronizer->syncEntry($entry);
		$this->invalidateEntryCaches($siteId, $entryId, $entry->getContentTypeSlug());

		$this->audit->record(
			sprintf('Updated directory entry #%d (%s)', $entryId, $policy),
			'directory_entry_owner_updated',
			'objects',
			$entryId,
			details: ['entryId' => $entryId, 'mode' => 'applied', 'editPolicy' => $policy],
			siteId: $siteId,
			actorType: $actorType,
		);
		$this->pipelineDispatcher?->dispatch($siteId, 'directory.entry_owner_updated', [
			'siteId' => $siteId,
			'entryId' => $entryId,
			'profileId' => (int) $profile->getId(),
			'mode' => 'applied',
		]);

		return [
			'mode' => 'applied',
			'entryId' => $entryId,
			'publishState' => $publishState,
			'message' => 'Your listing has been updated.',
		];
	}

	public function approvePendingEdit(int $siteId, int $linkId): CustomContentEntry
	{
		$link = $this->links->findOneBy(['id' => $linkId, 'siteId' => $siteId]);
		if (!$link instanceof DirectorySubmissionLink || !$link->hasPendingEdit()) {
			throw new NotFoundHttpException('No pending edit found for this submission link.');
		}

		$entry = $this->entries->find($link->getEntryId());
		if (!$entry instanceof CustomContentEntry || (int) $entry->getSiteId() !== $siteId) {
			throw new NotFoundHttpException('Directory entry not found.');
		}

		$pending = $link->getPendingEditPayload() ?? [];
		$title = is_string($pending['title'] ?? null) ? $pending['title'] : null;
		/** @var array<string,mixed> $values */
		$values = is_array($pending['values'] ?? null) ? $pending['values'] : [];
		/** @var list<int>|null $termIds */
		$termIds = is_array($pending['termIds'] ?? null) ? array_values(array_map('intval', $pending['termIds'])) : null;

		$lat = is_numeric($pending['latitude'] ?? null) ? (float) $pending['latitude'] : null;
		$lng = is_numeric($pending['longitude'] ?? null) ? (float) $pending['longitude'] : null;
		if (null !== $lat && null !== $lng && $lat >= -90.0 && $lat <= 90.0 && $lng >= -180.0 && $lng <= 180.0) {
			$values['geo'] = ['latitude' => $lat, 'longitude' => $lng];
		}

		$this->entityManager->getConnection()->transactional(function () use ($entry, $link, $title, $values, $termIds): void {
			$this->applyPatchToEntry($entry, $title, $values, $termIds);
			$link->setPendingEditPayload(null);
			$this->entityManager->flush();
		});

		$this->indexSynchronizer->syncEntry($entry);
		$this->invalidateEntryCaches($siteId, (int) $entry->getId(), $entry->getContentTypeSlug());

		$this->audit->record(
			sprintf('Approved and applied pending owner edit on entry #%d', (int) $entry->getId()),
			'directory_entry_owner_updated',
			'directory_submission_links',
			(int) $link->getId(),
			details: ['entryId' => (int) $entry->getId(), 'action' => 'approved_pending_edit'],
			siteId: $siteId,
		);

		return $entry;
	}

	public function rejectPendingEdit(int $siteId, int $linkId): void
	{
		$link = $this->links->findOneBy(['id' => $linkId, 'siteId' => $siteId]);
		if (!$link instanceof DirectorySubmissionLink || !$link->hasPendingEdit()) {
			throw new NotFoundHttpException('No pending edit found for this submission link.');
		}
		$link->setPendingEditPayload(null);
		$this->entityManager->flush();

		$this->audit->record(
			sprintf('Rejected pending owner edit on entry #%d', $link->getEntryId()),
			'directory_entry_owner_updated',
			'directory_submission_links',
			(int) $link->getId(),
			details: ['entryId' => $link->getEntryId(), 'action' => 'rejected_pending_edit'],
			siteId: $siteId,
		);
	}

	/** @return list<string> */
	private function allowedFieldTargets(DirectorySubmissionProfile $profile): array
	{
		$targets = array_values(array_map('trim', $profile->getFieldMap()));
		$geo = $profile->getGeoMap();
		if (is_string($geo['targetLatField'] ?? null) && '' !== trim($geo['targetLatField'])) {
			$targets[] = trim($geo['targetLatField']);
		}
		if (is_string($geo['targetLngField'] ?? null) && '' !== trim($geo['targetLngField'])) {
			$targets[] = trim($geo['targetLngField']);
		}

		return array_values(array_unique(array_filter($targets, static fn (string $t): bool => '' !== $t)));
	}

	/**
	 * @param array<string,mixed> $values
	 * @param list<int>|null      $termIds
	 */
	private function applyPatchToEntry(CustomContentEntry $entry, ?string $title, array $values, ?array $termIds): void
	{
		if (null !== $title && '' !== $title) {
			$entry->setTitle($title);
		}
		foreach ($values as $fieldName => $fieldValue) {
			if (null !== $fieldValue) {
				$entry->setProperty($fieldName, $fieldValue);
			}
		}
		$this->entityManager->flush();

		if (null !== $termIds) {
			$this->taxonomyService->assignTermsToObject($entry, $termIds);
		}
	}

	private function invalidateEntryCaches(int $siteId, int $entryId, string $contentTypeSlug): void
	{
		$this->cacheManager->bumpGeneration(DirectoryDefinition::class);
		$this->cacheTagInvalidator->invalidate($siteId, [
			$this->cacheTag->object($entryId),
			$this->cacheTag->listing($siteId, 'ct_'.$contentTypeSlug),
		]);
	}
}
