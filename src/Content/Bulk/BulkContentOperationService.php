<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Bulk;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Cache\Edge\CacheTagInvalidator;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubject;
use iikiti\CMS\Content\Translation\TranslationJobService;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Search\Service\IndexManager;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\CMS\Web\Taxonomy\TaxonomyService;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Transactional, permission-checked bulk content operations for pages and custom content entries.
 * Supports atomic (default) and partial execution modes, pre-flight dry-run validation,
 * post-commit side-effect buffering, and single batch summary audit entries.
 */
final class BulkContentOperationService
{
	public const MAX_ITEMS = 100;
	public const MAX_TARGET_LOCALES = 25;
	public const MAX_TERM_IDS = 100;
	public const MAX_LOCALE_TAG_LENGTH = 35;

	/** @var list<string> */
	public const ALLOWED_OBJECT_TYPES = ['page', 'customcontententry'];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private readonly ManagerRegistry $managerRegistry,
		private readonly ContentPublishingManager $publishingManager,
		private readonly ContentPublishingTypeRegistry $types,
		private readonly WorkflowAccessPolicy $accessPolicy,
		private readonly BulkOperationContext $bulkContext,
		private readonly ?TaxonomyService $taxonomyService = null,
		private readonly ?TranslationJobService $translationJobService = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?DatabaseCacheManager $cacheManager = null,
		private readonly ?RenderedFragmentCache $renderedFragmentCache = null,
		private readonly ?CacheTagInvalidator $tagInvalidator = null,
		private readonly ?IndexManager $indexManager = null,
		private readonly LoggerInterface $logger = new NullLogger(),
	) {
	}

	/**
	 * @param array<mixed>        $items
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	public function execute(
		BulkContentAction $action,
		array $items,
		array $params,
		User $actor,
		bool $atomic = true,
		bool $dryRun = false,
	): array {
		$deduped = $this->normalizeAndDedupeItems($items);
		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$isGlobalAdmin = $this->accessPolicy->isGlobalAdmin($actor);
		if (!$currentSite instanceof Site && !$isGlobalAdmin) {
			throw new AccessDeniedHttpException('A site context is required for bulk content operations.');
		}
		$effectiveSiteId = $currentSite instanceof Site && null !== $currentSite->getId() ? (int) $currentSite->getId() : 0;

		if (BulkContentAction::SetAuthor === $action && !$isGlobalAdmin && !$this->accessPolicy->canManageSite($actor, $currentSite)) {
			throw new AccessDeniedHttpException('You do not have permission to reassign content authorship in this site.');
		}

		// Step 1a: Format-only parameter validation (no DB queries before per-item authorization).
		$parsedParams = $this->parseParamsFormat($action, $params);

		// Step 1b: Per-item authorization & workflow pre-flight validation.
		$validItems = [];
		$failed = [];
		foreach ($deduped as $item) {
			try {
				$resolved = $this->validateItem($action, $item['objectType'], $item['objectId'], $parsedParams, $actor, $effectiveSiteId, $isGlobalAdmin);
				$validItems[] = $resolved;
			} catch (\Throwable $e) {
				$failed[] = [
					'objectType' => $item['objectType'],
					'objectId' => $item['objectId'],
					'error' => $this->sanitizeError($e),
					'status' => $this->statusForThrowable($e),
				];
			}
		}

		// Step 1c: DB-backed parameter validation runs ONLY after at least one item passed authorization
		// (prevents unprivileged cross-tenant user/term enumeration).
		$validatedParams = [] !== $validItems ?
			$this->validateParamsAgainstDatabase($action, $parsedParams, $validItems, $effectiveSiteId) :
			$parsedParams;

		if ($dryRun) {
			return [
				'dryRun' => true,
				'atomic' => $atomic,
				'action' => $action->value,
				'valid' => array_map(static fn (array $v): array => [
					'objectType' => $v['objectType'],
					'objectId' => $v['objectId'],
					'transition' => $v['transition'] ?? null,
				], $validItems),
				'failed' => $failed,
				'summary' => [
					'total' => count($deduped),
					'valid' => count($validItems),
					'failed' => count($failed),
				],
			];
		}

		if ($atomic && [] !== $failed) {
			return [
				'dryRun' => false,
				'atomic' => true,
				'rolledBack' => true,
				'action' => $action->value,
				'succeeded' => [],
				'failed' => $failed,
				'summary' => [
					'total' => count($deduped),
					'succeeded' => 0,
					'failed' => count($failed),
				],
				'httpStatus' => 422,
			];
		}

		if ($atomic) {
			return $this->executeAtomic($action, $validItems, $validatedParams, $actor, $effectiveSiteId, count($deduped));
		}

		return $this->executePartial($action, $validItems, $failed, $validatedParams, $actor, $effectiveSiteId, count($deduped));
	}

	/**
	 * @param list<array{objectType:string,objectId:int,subject:ContentWorkflowSubject,transition:?string}> $validItems
	 * @param array<string,mixed>                                                                           $params
	 *
	 * @return array<string,mixed>
	 */
	private function executeAtomic(
		BulkContentAction $action,
		array $validItems,
		array $params,
		User $actor,
		int $effectiveSiteId,
		int $totalCount,
	): array {
		$succeeded = [];
		$this->bulkContext->begin();
		try {
			$this->entityManager->wrapInTransaction(function () use ($action, $validItems, $params, $actor, $effectiveSiteId, $totalCount, &$succeeded): void {
				foreach ($validItems as $entry) {
					$succeeded[] = $this->applyToItem($action, $entry, $params, $actor);
				}
				$this->recordBatchAudit($action, true, $totalCount, count($succeeded), 0, $validItems, $effectiveSiteId, true);
			});
		} catch (\Throwable $e) {
			$this->bulkContext->rollback($this->cacheManager);
			$this->logger->warning('Atomic bulk content operation rolled back.', [
				'action' => $action->value,
				'error' => $e->getMessage(),
			]);

			return [
				'dryRun' => false,
				'atomic' => true,
				'rolledBack' => true,
				'action' => $action->value,
				'error' => $this->sanitizeError($e),
				'succeeded' => [],
				'failed' => array_map(fn (array $v): array => [
					'objectType' => $v['objectType'],
					'objectId' => $v['objectId'],
					'error' => $this->sanitizeError($e),
					'status' => $this->statusForThrowable($e),
				], $validItems),
				'summary' => [
					'total' => $totalCount,
					'succeeded' => 0,
					'failed' => $totalCount,
				],
				'httpStatus' => $e instanceof ConflictHttpException ? 409 : 422,
			];
		}

		// Commit deferred cache/search/Messenger side effects outside the transaction try/catch
		// so a post-commit dispatch error can never misreport committed DB work as rolled back.
		$this->bulkContext->commit($this->cacheManager, $this->renderedFragmentCache, $this->tagInvalidator, $this->indexManager);

		return [
			'dryRun' => false,
			'atomic' => true,
			'rolledBack' => false,
			'action' => $action->value,
			'succeeded' => $succeeded,
			'failed' => [],
			'summary' => [
				'total' => $totalCount,
				'succeeded' => count($succeeded),
				'failed' => 0,
			],
		];
	}

	/**
	 * @param list<array{objectType:string,objectId:int,subject:ContentWorkflowSubject,transition:?string}> $validItems
	 * @param list<array{objectType:string,objectId:int,error:string,status:int}>                           $failed
	 * @param array<string,mixed>                                                                           $params
	 *
	 * @return array<string,mixed>
	 */
	private function executePartial(
		BulkContentAction $action,
		array $validItems,
		array $failed,
		array $params,
		User $actor,
		int $effectiveSiteId,
		int $totalCount,
	): array {
		$succeeded = [];
		$succeededEntries = [];
		$actorId = null !== $actor->getId() ? (int) $actor->getId() : null;

		$emClosed = false;
		$this->bulkContext->begin();
		foreach ($validItems as $entry) {
			if ($emClosed) {
				$failed[] = [
					'objectType' => $entry['objectType'],
					'objectId' => $entry['objectId'],
					'error' => 'Aborted after an earlier database error closed the entity manager.',
					'status' => 500,
				];
				continue;
			}
			try {
				$em = $this->activeEntityManager();
				$actor = $this->ensureManagedActor($em, $actor, $actorId);
				if (!$em->contains($entry['subject']->object)) {
					$entry['subject'] = $this->publishingManager->authorizeTarget(
						$entry['objectType'],
						$entry['objectId'],
						$actor,
						$this->requiredActionFor($action, $params),
					);
				}

				$itemResult = null;
				$em->wrapInTransaction(function () use ($action, $entry, $params, $actor, &$itemResult): void {
					$itemResult = $this->applyToItem($action, $entry, $params, $actor);
				});
				if (null !== $itemResult) {
					$succeeded[] = $itemResult;
					$succeededEntries[] = $entry;
				}
			} catch (\Throwable $e) {
				if (!$this->entityManager->isOpen()) {
					$reset = $this->managerRegistry->resetManager();
					if ($reset instanceof EntityManagerInterface) {
						$this->entityManager = $reset;
					}
					// Collaborating services (ContentPublishingManager, TranslationJobService, AuditRecorder)
					// still hold the closed EntityManager instance; abort remaining items cleanly.
					$emClosed = true;
				}
				$failed[] = [
					'objectType' => $entry['objectType'],
					'objectId' => $entry['objectId'],
					'error' => $this->sanitizeError($e),
					'status' => $this->statusForThrowable($e),
				];
			}
		}

		if ([] !== $succeeded) {
			$this->bulkContext->commit($this->cacheManager, $this->renderedFragmentCache, $this->tagInvalidator, $this->indexManager);
		} else {
			$this->bulkContext->rollback($this->cacheManager);
		}

		if ($this->entityManager->isOpen() && (!$emClosed || [] !== $succeededEntries)) {
			try {
				$this->recordBatchAudit($action, false, $totalCount, count($succeeded), count($failed), $succeededEntries, $effectiveSiteId, true);
			} catch (\Throwable $e) {
				$this->logger->error('Failed to record partial bulk audit summary.', ['error' => $e->getMessage()]);
			}
		}

		return [
			'dryRun' => false,
			'atomic' => false,
			'rolledBack' => false,
			'action' => $action->value,
			'succeeded' => $succeeded,
			'failed' => $failed,
			'summary' => [
				'total' => $totalCount,
				'succeeded' => count($succeeded),
				'failed' => count($failed),
			],
		];
	}

	/**
	 * @param array{objectType:string,objectId:int,subject:ContentWorkflowSubject,transition:?string} $entry
	 * @param array<string,mixed>                                                                     $params
	 *
	 * @return array<string,mixed>
	 */
	private function applyToItem(BulkContentAction $action, array $entry, array $params, User $actor): array
	{
		$objectType = $entry['objectType'];
		$objectId = $entry['objectId'];
		$object = $entry['subject']->object;

		return match ($action) {
			BulkContentAction::Publish,
			BulkContentAction::Unpublish,
			BulkContentAction::Archive,
			BulkContentAction::Transition => [
				'objectType' => $objectType,
				'objectId' => $objectId,
				'result' => $this->publishingManager->applyTransition(
					$objectType,
					$objectId,
					(string) $entry['transition'],
					is_array($params['payload'] ?? null) ? $params['payload'] : [],
					$actor,
				),
			],
			BulkContentAction::AssignTerms => $this->applyAssignTerms($objectType, $objectId, $object, $params),
			BulkContentAction::SetAuthor => $this->applySetAuthor($objectType, $objectId, $object, (int) $params['authorId']),
			BulkContentAction::SetLocale => $this->applySetLocale($objectType, $objectId, $object, $params),
			BulkContentAction::CreateTranslationJobs => $this->applyCreateTranslationJobs($objectType, $objectId, $object, $params, $actor),
		};
	}

	/**
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	private function applyAssignTerms(string $objectType, int $objectId, DbObject $object, array $params): array
	{
		if (null === $this->taxonomyService) {
			throw new BadRequestHttpException('Taxonomy service is not available.');
		}
		$mode = (string) $params['mode'];
		/** @var list<int> $termIds */
		$termIds = $params['termIds'];
		$existing = $this->taxonomyService->getTermIdsForObject($objectId);

		$final = match ($mode) {
			'add' => array_values(array_unique(array_merge($existing, $termIds))),
			'remove' => array_values(array_diff($existing, $termIds)),
			default => $termIds,
		};

		$this->taxonomyService->assignTermsToObject($object, $final);

		return [
			'objectType' => $objectType,
			'objectId' => $objectId,
			'termIds' => $final,
		];
	}

	/** @return array<string,mixed> */
	private function applySetAuthor(string $objectType, int $objectId, DbObject $object, int $authorId): array
	{
		$object->setCreatorId($authorId);

		return [
			'objectType' => $objectType,
			'objectId' => $objectId,
			'authorId' => $authorId,
		];
	}

	/**
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	private function applySetLocale(string $objectType, int $objectId, DbObject $object, array $params): array
	{
		/** @var LocaleTag $localeTag */
		$localeTag = $params['localeTag'];
		/** @var list<LocaleTag>|null $supportedContentLocales */
		$supportedContentLocales = $params['supportedContentLocales'];

		$object->setLocaleSettings(
			$localeTag,
			$object->getSupportedUiLocales(),
			$supportedContentLocales ?? $object->getSupportedContentLocales(),
		);

		return [
			'objectType' => $objectType,
			'objectId' => $objectId,
			'locale' => $localeTag->getTag(),
		];
	}

	/**
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	private function applyCreateTranslationJobs(string $objectType, int $objectId, DbObject $object, array $params, User $actor): array
	{
		if (null === $this->translationJobService) {
			throw new BadRequestHttpException('Translation job service is not available.');
		}
		/** @var list<string> $targetLocales */
		$targetLocales = $params['targetLocales'];
		$jobs = $this->translationJobService->createForObject(
			source: $object,
			objectType: $objectType,
			targetLocales: $targetLocales,
			sourceLocale: is_string($params['sourceLocale'] ?? null) ? $params['sourceLocale'] : null,
			providerKey: is_string($params['providerKey'] ?? null) ? $params['providerKey'] : null,
			actor: $actor,
			deferDispatch: true,
		);

		return [
			'objectType' => $objectType,
			'objectId' => $objectId,
			'jobs' => $jobs,
		];
	}

	/**
	 * @param array<string,mixed> $params
	 *
	 * @return array{objectType:string,objectId:int,subject:ContentWorkflowSubject,transition:?string}
	 */
	private function validateItem(
		BulkContentAction $action,
		string $objectType,
		int $objectId,
		array $params,
		User $actor,
		int $effectiveSiteId,
		bool $isGlobalAdmin,
	): array {
		$requiredAction = $this->requiredActionFor($action, $params);
		$subject = $this->publishingManager->authorizeTarget($objectType, $objectId, $actor, $requiredAction);

		// Strict tenant rule: every item must belong to the current site (or site_id 0 for global admin).
		$itemSiteId = (int) $subject->object->getSiteId();
		if ($itemSiteId !== $effectiveSiteId && !($isGlobalAdmin && 0 === $itemSiteId)) {
			throw new NotFoundHttpException('Content target not found in the active site.');
		}

		$resolvedTransition = null;
		if (in_array($action, [BulkContentAction::Publish, BulkContentAction::Unpublish, BulkContentAction::Archive, BulkContentAction::Transition], true)) {
			$status = $this->publishingManager->getStatus($objectType, $objectId, $actor);
			/** @var list<string> $enabled */
			$enabled = is_array($status['enabledTransitions'] ?? null) ? $status['enabledTransitions'] : [];

			$candidates = match ($action) {
				BulkContentAction::Publish => ['publish_now'],
				BulkContentAction::Unpublish => ['unpublish'],
				BulkContentAction::Archive => ['archive', 'archive_draft'],
				BulkContentAction::Transition => [(string) $params['transition']],
			};

			foreach ($candidates as $candidate) {
				if (in_array($candidate, $enabled, true)) {
					$resolvedTransition = $candidate;
					break;
				}
			}
			if (null === $resolvedTransition) {
				throw new UnprocessableEntityHttpException(sprintf('Action "%s" is not currently allowed for %s #%d (state: %s).', $action->value, $objectType, $objectId, (string) ($status['lifecycleState'] ?? 'unknown')));
			}
		}

		return [
			'objectType' => $objectType,
			'objectId' => $objectId,
			'subject' => $subject,
			'transition' => $resolvedTransition,
		];
	}

	/**
	 * Format-only parameter validation (no DB queries).
	 *
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	private function parseParamsFormat(BulkContentAction $action, array $params): array
	{
		return match ($action) {
			BulkContentAction::Publish,
			BulkContentAction::Unpublish,
			BulkContentAction::Archive => $params,
			BulkContentAction::Transition => $this->validateTransitionParams($params),
			BulkContentAction::AssignTerms => $this->parseAssignTermsFormat($params),
			BulkContentAction::SetAuthor => $this->parseSetAuthorFormat($params),
			BulkContentAction::SetLocale => $this->validateSetLocaleParams($params),
			BulkContentAction::CreateTranslationJobs => $this->validateTranslationJobParams($params),
		};
	}

	/**
	 * DB-backed parameter validation executed only after per-item authorization succeeds.
	 *
	 * @param array<string,mixed>                                                                           $params
	 * @param list<array{objectType:string,objectId:int,subject:ContentWorkflowSubject,transition:?string}> $validItems
	 *
	 * @return array<string,mixed>
	 */
	private function validateParamsAgainstDatabase(BulkContentAction $action, array $params, array $validItems, int $effectiveSiteId): array
	{
		if (BulkContentAction::AssignTerms === $action) {
			/** @var list<int> $termIds */
			$termIds = $params['termIds'];
			if ([] !== $termIds) {
				$hasGlobalTarget = false;
				foreach ($validItems as $v) {
					if (0 === (int) $v['subject']->object->getSiteId()) {
						$hasGlobalTarget = true;
						break;
					}
				}
				$repo = $this->entityManager->getRepository(TaxonomyTerm::class);
				$found = $repo->findBy(['id' => $termIds]);
				$validFound = 0;
				foreach ($found as $term) {
					$termSiteId = (int) $term->getSiteId();
					if ($hasGlobalTarget && 0 !== $termSiteId) {
						throw new BadRequestHttpException('Site-scoped taxonomy terms cannot be assigned to global objects.');
					}
					if (0 === $termSiteId || $termSiteId === $effectiveSiteId) {
						++$validFound;
					}
				}
				if ($validFound !== count($termIds)) {
					throw new BadRequestHttpException('One or more taxonomy terms were not found in the active site.');
				}
			}
		} elseif (BulkContentAction::SetAuthor === $action) {
			$authorId = (int) $params['authorId'];
			$author = $this->entityManager->find(User::class, $authorId);
			if (
				!$author instanceof User ||
				($effectiveSiteId > 0 && !$author->registeredToSite($effectiveSiteId) && !$this->accessPolicy->isGlobalAdmin($author))
			) {
				throw new BadRequestHttpException('Target author is not available in the active site.');
			}
		}

		return $params;
	}

	/**
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	private function validateTransitionParams(array $params): array
	{
		$transition = is_string($params['transition'] ?? null) ? trim($params['transition']) : '';
		if ('' === $transition || 1 !== preg_match('/^[a-z][a-z0-9_]{1,63}$/', $transition)) {
			throw new BadRequestHttpException('A valid transition name is required.');
		}

		return ['transition' => $transition, 'payload' => is_array($params['payload'] ?? null) ? $params['payload'] : []];
	}

	/**
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	private function parseAssignTermsFormat(array $params): array
	{
		$mode = is_string($params['mode'] ?? null) ? trim($params['mode']) : 'replace';
		if (!in_array($mode, ['add', 'remove', 'replace'], true)) {
			throw new BadRequestHttpException('assign_terms mode must be add, remove, or replace.');
		}
		$rawIds = $params['termIds'] ?? null;
		if (!is_array($rawIds)) {
			throw new BadRequestHttpException('termIds must be an array of positive integers.');
		}
		if (count($rawIds) > self::MAX_TERM_IDS) {
			throw new BadRequestHttpException(sprintf('A maximum of %d termIds may be specified.', self::MAX_TERM_IDS));
		}
		$termIds = [];
		foreach ($rawIds as $rawId) {
			if (!is_int($rawId) && !(is_string($rawId) && ctype_digit($rawId))) {
				throw new BadRequestHttpException('termIds must contain positive integers.');
			}
			$id = (int) $rawId;
			if ($id <= 0) {
				throw new BadRequestHttpException('termIds must contain positive integers.');
			}
			$termIds[$id] = $id;
		}
		$termIds = array_values($termIds);
		if ('replace' !== $mode && [] === $termIds) {
			throw new BadRequestHttpException('At least one termId is required for add/remove mode.');
		}

		return ['mode' => $mode, 'termIds' => $termIds];
	}

	/**
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	private function parseSetAuthorFormat(array $params): array
	{
		$rawAuthorId = $params['authorId'] ?? null;
		if (!is_int($rawAuthorId) && !(is_string($rawAuthorId) && ctype_digit($rawAuthorId))) {
			throw new BadRequestHttpException('authorId must be a positive integer.');
		}
		$authorId = (int) $rawAuthorId;
		if ($authorId <= 0) {
			throw new BadRequestHttpException('authorId must be a positive integer.');
		}

		return ['authorId' => $authorId];
	}

	/**
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	private function validateSetLocaleParams(array $params): array
	{
		$rawLocale = is_string($params['locale'] ?? null) ? trim($params['locale']) : '';
		$localeTag = '' !== $rawLocale ? LocaleTag::tryFromString($rawLocale) : null;
		if (null === $localeTag || strlen($localeTag->getTag()) > self::MAX_LOCALE_TAG_LENGTH) {
			throw new BadRequestHttpException('A valid BCP 47 locale (max 35 chars) is required.');
		}

		$supported = null;
		if (array_key_exists('supportedContentLocales', $params) && null !== $params['supportedContentLocales']) {
			if (!is_array($params['supportedContentLocales'])) {
				throw new BadRequestHttpException('supportedContentLocales must be an array of BCP 47 tags.');
			}
			if (count($params['supportedContentLocales']) > self::MAX_TARGET_LOCALES) {
				throw new BadRequestHttpException(sprintf('A maximum of %d supportedContentLocales may be specified.', self::MAX_TARGET_LOCALES));
			}
			$supported = [];
			foreach ($params['supportedContentLocales'] as $raw) {
				$tag = is_string($raw) ? LocaleTag::tryFromString(trim($raw)) : null;
				if (null === $tag || strlen($tag->getTag()) > self::MAX_LOCALE_TAG_LENGTH) {
					throw new BadRequestHttpException('Invalid BCP 47 tag in supportedContentLocales.');
				}
				$supported[] = $tag;
			}
		}

		return ['localeTag' => $localeTag, 'supportedContentLocales' => $supported];
	}

	/**
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	private function validateTranslationJobParams(array $params): array
	{
		$rawTargets = $params['targetLocales'] ?? null;
		if (!is_array($rawTargets) || [] === $rawTargets) {
			throw new BadRequestHttpException('targetLocales must be a non-empty array of BCP 47 tags.');
		}
		if (count($rawTargets) > self::MAX_TARGET_LOCALES) {
			throw new BadRequestHttpException(sprintf('A maximum of %d targetLocales may be requested at once.', self::MAX_TARGET_LOCALES));
		}
		$targets = [];
		foreach ($rawTargets as $raw) {
			$tag = is_string($raw) ? LocaleTag::tryFromString(trim($raw)) : null;
			if (null === $tag || strlen($tag->getTag()) > self::MAX_LOCALE_TAG_LENGTH) {
				throw new BadRequestHttpException('Invalid BCP 47 tag in targetLocales.');
			}
			$targets[$tag->getTag()] = $tag->getTag();
		}

		$sourceLocale = null;
		if (array_key_exists('sourceLocale', $params) && null !== $params['sourceLocale']) {
			if (!is_string($params['sourceLocale'])) {
				throw new BadRequestHttpException('sourceLocale must be a BCP 47 string.');
			}
			if ('' !== trim($params['sourceLocale'])) {
				$parsedSource = LocaleTag::tryFromString(trim($params['sourceLocale']));
				if (null === $parsedSource || strlen($parsedSource->getTag()) > self::MAX_LOCALE_TAG_LENGTH) {
					throw new BadRequestHttpException('Invalid BCP 47 tag in sourceLocale.');
				}
				$sourceLocale = $parsedSource->getTag();
			}
		}

		$providerKey = is_string($params['providerKey'] ?? null) && '' !== trim($params['providerKey']) ? trim($params['providerKey']) : null;

		return [
			'targetLocales' => array_values($targets),
			'sourceLocale' => $sourceLocale,
			'providerKey' => $providerKey,
		];
	}

	/**
	 * @param array<mixed> $items
	 *
	 * @return list<array{objectType:string,objectId:int}>
	 */
	private function normalizeAndDedupeItems(array $items): array
	{
		if ([] === $items) {
			throw new BadRequestHttpException('At least one content item is required.');
		}
		if (count($items) > self::MAX_ITEMS) {
			throw new BadRequestHttpException(sprintf('A maximum of %d items may be processed per bulk request.', self::MAX_ITEMS));
		}

		$deduped = [];
		$seen = [];
		foreach ($items as $item) {
			if (!is_array($item)) {
				throw new BadRequestHttpException('Each item must be an object with objectType and objectId.');
			}
			$rawType = isset($item['objectType']) && is_string($item['objectType']) ? trim($item['objectType']) : '';
			$rawId = $item['objectId'] ?? null;
			$objectId = is_int($rawId) || (is_string($rawId) && ctype_digit($rawId)) ? (int) $rawId : 0;
			$normalizedType = '' !== $rawType ? $this->types->normalizeTypeAlias($rawType) : '';

			if (!in_array($normalizedType, self::ALLOWED_OBJECT_TYPES, true)) {
				throw new BadRequestHttpException(sprintf('Bulk content operations only support page and customcontententry (got "%s").', $rawType));
			}
			if ($objectId <= 0) {
				throw new BadRequestHttpException('Each item must have a positive integer objectId.');
			}
			$key = $normalizedType.':'.$objectId;
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$deduped[] = ['objectType' => $normalizedType, 'objectId' => $objectId];
		}

		return $deduped;
	}

	/**
	 * @param array<string,mixed> $params
	 *
	 * @return 'publish'|'read'|'write'
	 */
	private function requiredActionFor(BulkContentAction $action, array $params): string
	{
		return match ($action) {
			BulkContentAction::Publish,
			BulkContentAction::Unpublish,
			BulkContentAction::Archive => 'publish',
			BulkContentAction::Transition => $this->publishingManager->requiredPermissionForTransition((string) ($params['transition'] ?? '')),
			BulkContentAction::AssignTerms,
			BulkContentAction::SetAuthor,
			BulkContentAction::SetLocale,
			BulkContentAction::CreateTranslationJobs => 'write',
		};
	}

	/**
	 * @param list<array{objectType:string,objectId:int,subject:ContentWorkflowSubject,transition:?string}> $items
	 */
	private function recordBatchAudit(
		BulkContentAction $action,
		bool $atomic,
		int $total,
		int $succeeded,
		int $failed,
		array $items,
		int $siteId,
		bool $flush,
	): void {
		if (null === $this->auditRecorder) {
			return;
		}
		$itemRefs = array_map(static fn (array $i): string => $i['objectType'].':'.$i['objectId'], $items);
		$truncated = count($itemRefs) > 25;
		$this->auditRecorder->record(
			summary: sprintf(
				'Bulk %s (%s): %d/%d succeeded, %d failed',
				$action->value,
				$atomic ? 'atomic' : 'partial',
				$succeeded,
				$total,
				$failed,
			),
			action: 'bulk_content_operation',
			objectType: 'content_bulk',
			details: [
				'action' => $action->value,
				'atomic' => $atomic,
				'total' => $total,
				'succeeded' => $succeeded,
				'failed' => $failed,
				'items' => array_slice($itemRefs, 0, 25),
				'items_truncated' => $truncated,
			],
			siteId: $siteId > 0 ? $siteId : null,
			flush: $flush,
		);
	}

	private function activeEntityManager(): EntityManagerInterface
	{
		if (!$this->entityManager->isOpen()) {
			$reset = $this->managerRegistry->resetManager();
			if ($reset instanceof EntityManagerInterface) {
				$this->entityManager = $reset;
			}
		}

		return $this->entityManager;
	}

	private function ensureManagedActor(EntityManagerInterface $em, User $actor, ?int $actorId): User
	{
		if ($em->contains($actor) || null === $actorId) {
			return $actor;
		}
		$reloaded = $em->find(User::class, $actorId);

		return $reloaded instanceof User ? $reloaded : $actor;
	}

	private function sanitizeError(\Throwable $e): string
	{
		if ($e instanceof HttpExceptionInterface || $e instanceof \InvalidArgumentException) {
			return $e->getMessage();
		}

		return 'Bulk operation failed due to an internal error.';
	}

	private function statusForThrowable(\Throwable $e): int
	{
		if ($e instanceof HttpExceptionInterface) {
			return $e->getStatusCode();
		}
		if ($e instanceof \InvalidArgumentException) {
			return 422;
		}

		return 500;
	}
}
