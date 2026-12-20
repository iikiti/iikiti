<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Content;

use Doctrine\ORM\OptimisticLockException;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Content\Publishing\PrePublishCheckBlockedException;
use iikiti\CMS\Content\Publishing\ScheduledListCriteria;
use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\ImpactGuardService;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Exception\DigitalAssetPublishBlockedException;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Editorial publishing workflow & scheduling API for any publishable DbObject or site_home.
 * Authenticated via X-AUTH-TOKEN / session and automatically cataloged for MCP.
 */
#[AsController]
#[Route('/api/content/publishing')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class ContentPublishingController extends AppController
{
	#[Route('/scheduled', name: 'api_content_publishing_scheduled', methods: ['GET'])]
	public function scheduled(Request $request, ContentPublishingManager $manager): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		$siteIdParam = $request->query->get('siteId');
		$siteId = null;
		if (null !== $siteIdParam && '' !== $siteIdParam) {
			$siteId = filter_var($siteIdParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (false === $siteId) {
				return $this->json(['error' => 'Invalid siteId filter'], Response::HTTP_BAD_REQUEST);
			}
		} elseif (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$siteId = (int) SiteRegistry::getCurrent()->getId();
		}

		$objectType = $request->query->get('objectType');
		$objectType = is_string($objectType) && '' !== trim($objectType) ? trim($objectType) : null;

		$status = $request->query->get('status');
		$status = is_string($status) && '' !== trim($status) ? trim($status) : null;

		$haltedParam = $request->query->get('halted');
		$halted = null;
		if (null !== $haltedParam && '' !== $haltedParam) {
			$halted = filter_var($haltedParam, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		}

		$search = $request->query->get('search');
		$search = is_string($search) && '' !== trim($search) ? trim($search) : null;

		$limitParam = $request->query->get('limit', '100');
		$limit = ctype_digit($limitParam) ? max(1, min(200, (int) $limitParam)) : 100;

		try {
			$criteria = $this->parseScheduledCriteria($request);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->listScheduled($user, $siteId, $objectType, $status, $halted, $search, $limit, $criteria),
		));
	}

	/** @throws \InvalidArgumentException on any malformed calendar filter */
	private function parseScheduledCriteria(Request $request): ?ScheduledListCriteria
	{
		$parseDate = static function (mixed $raw, string $name): ?\DateTimeImmutable {
			if (null === $raw || '' === $raw) {
				return null;
			}
			if (!is_string($raw)) {
				throw new \InvalidArgumentException(sprintf('%s must be an ISO-8601 datetime.', $name));
			}
			try {
				return new \DateTimeImmutable($raw);
			} catch (\Exception) {
				throw new \InvalidArgumentException(sprintf('%s must be an ISO-8601 datetime.', $name));
			}
		};
		$text = static function (mixed $raw): ?string {
			return is_string($raw) && '' !== trim($raw) ? trim($raw) : null;
		};

		$locale = $text($request->query->get('locale'));
		if (null !== $locale) {
			$locale = \iikiti\CMS\Value\LocaleTag::tryFromString($locale)?->getTag() ?? throw new \InvalidArgumentException('locale must be a valid BCP 47 tag.');
		}
		$releaseRaw = $request->query->get('releaseId');
		$releaseId = null;
		if (null !== $releaseRaw && '' !== $releaseRaw) {
			$releaseId = filter_var($releaseRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (false === $releaseId) {
				throw new \InvalidArgumentException('releaseId must be a positive integer.');
			}
		}
		$contentType = $text($request->query->get('contentType'));
		if (null !== $contentType && 1 !== preg_match('/^[a-z0-9_-]{1,64}$/', $contentType)) {
			throw new \InvalidArgumentException('contentType must be a valid content type slug.');
		}

		$criteria = new ScheduledListCriteria(
			from: $parseDate($request->query->get('from'), 'from'),
			to: $parseDate($request->query->get('to'), 'to'),
			contentTypeSlug: $contentType,
			locale: $locale,
			releaseId: $releaseId,
		);

		return $criteria->isEmpty() ? null : $criteria;
	}

	#[Route('/bulk/schedule', name: 'api_content_publishing_bulk_schedule', methods: ['POST'])]
	public function bulkSchedule(Request $request, ContentPublishingManager $manager): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		$payload = $this->payload($request);
		$items = $this->normalizeBulkItems($payload['items'] ?? null);
		if (null === $items) {
			return $this->json(['error' => 'items must be a non-empty list of {objectType, objectId} objects (max 100)'], Response::HTTP_BAD_REQUEST);
		}

		$publishAt = $payload['publishAt'] ?? null;
		if (null !== $publishAt && !is_string($publishAt)) {
			return $this->json(['error' => 'publishAt must be an ISO-8601 datetime string or null'], Response::HTTP_BAD_REQUEST);
		}
		$unpublishAt = $payload['unpublishAt'] ?? null;
		if (null !== $unpublishAt && !is_string($unpublishAt)) {
			return $this->json(['error' => 'unpublishAt must be an ISO-8601 datetime string or null'], Response::HTTP_BAD_REQUEST);
		}

		$normalizedPublishAt = null !== $publishAt && '' !== trim($publishAt) ? trim($publishAt) : null;
		$normalizedUnpublishAt = null !== $unpublishAt && '' !== trim($unpublishAt) ? trim($unpublishAt) : null;
		if (null === $normalizedPublishAt && null === $normalizedUnpublishAt) {
			return $this->json(['error' => 'At least one of publishAt or unpublishAt is required'], Response::HTTP_BAD_REQUEST);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->bulkSchedule($items, $normalizedPublishAt, $normalizedUnpublishAt, $user),
		));
	}

	#[Route('/bulk/cancel-schedule', name: 'api_content_publishing_bulk_cancel_schedule', methods: ['POST'])]
	public function bulkCancelSchedule(Request $request, ContentPublishingManager $manager): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		$payload = $this->payload($request);
		$items = $this->normalizeBulkItems($payload['items'] ?? null);
		if (null === $items) {
			return $this->json(['error' => 'items must be a non-empty list of {objectType, objectId} objects (max 100)'], Response::HTTP_BAD_REQUEST);
		}

		$target = is_string($payload['target'] ?? null) && '' !== trim($payload['target']) ? trim($payload['target']) : 'all';
		if (!in_array($target, ['all', 'publish', 'unpublish'], true)) {
			return $this->json(['error' => 'target must be one of: all, publish, unpublish'], Response::HTTP_BAD_REQUEST);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->bulkCancelSchedule($items, $target, $user),
		));
	}

	#[Route('/{type}/{id}', name: 'api_content_publishing_status', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function status(
		string $type,
		string $id,
		ContentPublishingManager $manager,
		ContentPublishingTypeRegistry $types,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($types->normalizeTypeAlias($type))) {
			return $this->json(['error' => 'Publishable target not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->getStatus($type, $targetId, $user),
		));
	}

	#[Route('/{type}/{id}/workflow', name: 'api_content_publishing_select_workflow', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function selectWorkflow(
		Request $request,
		string $type,
		string $id,
		ContentPublishingManager $manager,
		ContentPublishingTypeRegistry $types,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($types->normalizeTypeAlias($type))) {
			return $this->json(['error' => 'Publishable target not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->payload($request);
		$defId = $payload['workflowDefinitionId'] ?? null;
		if (!is_scalar($defId) || !ctype_digit((string) $defId) || (int) $defId <= 0) {
			return $this->json(['error' => 'workflowDefinitionId must be a positive integer'], Response::HTTP_BAD_REQUEST);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->selectWorkflow($type, $targetId, (int) $defId, $user),
		));
	}

	#[Route('/{type}/{id}/transitions/{transition}', name: 'api_content_publishing_transition', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function transition(
		Request $request,
		string $type,
		string $id,
		string $transition,
		ContentPublishingManager $manager,
		ContentPublishingTypeRegistry $types,
		ImpactGuardService $impactGuard,
		SiteAccessPolicy $siteAccessPolicy,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($types->normalizeTypeAlias($type))) {
			return $this->json(['error' => 'Publishable target not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->payload($request);

		return $this->runGuarded(function () use ($request, $type, $targetId, $transition, $payload, $user, $manager, $types, $impactGuard, $siteAccessPolicy): JsonResponse {
			if (in_array($transition, ['unpublish', 'archive'], true)) {
				// Authorize the exact transition permission (publish) BEFORE
				// inspecting inbound references so write-only users get 403, not 409.
				$subject = $manager->authorizeTarget($type, $targetId, $user, $manager->requiredPermissionForTransition($transition));
				$canonicalType = EntityReferenceTypeAliases::normalize($types->normalizeTypeAlias($type));
				$subjectSiteId = $subject->getEffectiveSiteId();
				$isGlobal = $siteAccessPolicy->isGlobalAdmin($user);
				$activeSiteId = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
				$siteId = $subjectSiteId > 0 ? $subjectSiteId : $activeSiteId;
				$crossSiteAdmin = 0 === $subjectSiteId && $isGlobal;
				$force = in_array($request->query->getString('force', '0'), ['1', 'true'], true) ||
					true === ($payload['force'] ?? false);
				$impactGuard->assertCanProceed($canonicalType, (string) $targetId, $transition, $siteId, $force, $user, $crossSiteAdmin);
			}

			return $this->json($manager->applyTransition($type, $targetId, $transition, $payload, $user));
		});
	}

	#[Route('/{type}/{id}/schedule', name: 'api_content_publishing_schedule', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function schedule(
		Request $request,
		string $type,
		string $id,
		ContentPublishingManager $manager,
		ContentPublishingTypeRegistry $types,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($types->normalizeTypeAlias($type))) {
			return $this->json(['error' => 'Publishable target not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->payload($request);
		$publishAt = $payload['publishAt'] ?? null;
		if (null !== $publishAt && !is_string($publishAt)) {
			return $this->json(['error' => 'publishAt must be an ISO-8601 datetime string or null'], Response::HTTP_BAD_REQUEST);
		}
		$unpublishAt = $payload['unpublishAt'] ?? null;
		if (null !== $unpublishAt && !is_string($unpublishAt)) {
			return $this->json(['error' => 'unpublishAt must be an ISO-8601 datetime string or null'], Response::HTTP_BAD_REQUEST);
		}

		$normalizedPublishAt = null !== $publishAt && '' !== trim($publishAt) ? trim($publishAt) : null;
		$normalizedUnpublishAt = null !== $unpublishAt && '' !== trim($unpublishAt) ? trim($unpublishAt) : null;
		if (null === $normalizedPublishAt && null === $normalizedUnpublishAt) {
			return $this->json(['error' => 'At least one of publishAt or unpublishAt is required'], Response::HTTP_BAD_REQUEST);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->schedule($type, $targetId, $normalizedPublishAt, $normalizedUnpublishAt, $user),
		));
	}

	#[Route('/{type}/{id}/schedule', name: 'api_content_publishing_cancel_schedule', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function cancelSchedule(
		Request $request,
		string $type,
		string $id,
		ContentPublishingManager $manager,
		ContentPublishingTypeRegistry $types,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($types->normalizeTypeAlias($type))) {
			return $this->json(['error' => 'Publishable target not found'], Response::HTTP_NOT_FOUND);
		}

		$targetParam = $request->query->get('target', 'all');
		$target = '' !== trim($targetParam) ? trim($targetParam) : 'all';

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->cancelSchedule($type, $targetId, $user, $target),
		));
	}

	#[Route('/{type}/{id}/schedule/retry', name: 'api_content_publishing_retry_schedule', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function retrySchedule(
		Request $request,
		string $type,
		string $id,
		ContentPublishingManager $manager,
		ContentPublishingTypeRegistry $types,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($types->normalizeTypeAlias($type))) {
			return $this->json(['error' => 'Publishable target not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->payload($request);
		$runNow = (bool) ($payload['runNow'] ?? false);

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->retrySchedule($type, $targetId, $runNow, $user),
		));
	}

	#[Route('/{type}/{id}/reopen', name: 'api_content_publishing_reopen', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function reopen(
		string $type,
		string $id,
		ContentPublishingManager $manager,
		ContentPublishingTypeRegistry $types,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($types->normalizeTypeAlias($type))) {
			return $this->json(['error' => 'Publishable target not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->reopenArchived($type, $targetId, $user),
		));
	}

	/** @param callable(): JsonResponse $action */
	private function runGuarded(callable $action): JsonResponse
	{
		try {
			return $action();
		} catch (NotFoundHttpException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException $e) {
			$msg = $e->getMessage();

			return $this->json(['error' => '' !== $msg ? $msg : 'Forbidden'], Response::HTTP_FORBIDDEN);
		} catch (DigitalAssetPublishBlockedException $e) {
			return $this->json(['error' => $e->getMessage(), 'details' => $e->getDetails()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (PrePublishCheckBlockedException $e) {
			return $this->json(['ok' => false, 'error' => $e->getMessage(), 'violations' => $e->getViolationsAsArray()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (BadRequestHttpException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (EntityImpactConflictException $e) {
			return $this->json($e->toResponsePayload(), Response::HTTP_CONFLICT);
		} catch (ConflictHttpException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\LogicException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		} catch (OptimisticLockException) {
			return $this->json(['error' => 'Stale update: the publishing workflow state changed concurrently.'], Response::HTTP_CONFLICT);
		}
	}

	/** @return list<array{objectType:string,objectId:int}>|null */
	private function normalizeBulkItems(mixed $raw): ?array
	{
		if (!is_array($raw) || [] === $raw || count($raw) > 100) {
			return null;
		}
		$items = [];
		foreach ($raw as $entry) {
			if (!is_array($entry)) {
				return null;
			}
			$objectType = $entry['objectType'] ?? null;
			$objectId = $entry['objectId'] ?? null;
			if (!is_string($objectType) || '' === trim($objectType) || !is_scalar($objectId)) {
				return null;
			}
			$validatedId = $this->positiveInt((string) $objectId);
			if (null === $validatedId) {
				return null;
			}
			$items[] = [
				'objectType' => trim($objectType),
				'objectId' => $validatedId,
			];
		}

		return $items;
	}

	private function positiveInt(string $raw): ?int
	{
		$validated = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX]]);

		return false === $validated ? null : $validated;
	}

	/** @return array<string,mixed> */
	private function payload(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
