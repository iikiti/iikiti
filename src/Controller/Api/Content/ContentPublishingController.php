<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Content;

use Doctrine\ORM\OptimisticLockException;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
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
			$siteId = filter_var($siteIdParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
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

		$limitParam = $request->query->get('limit', '100');
		$limit = ctype_digit((string) $limitParam) ? max(1, min(200, (int) $limitParam)) : 100;

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->listScheduled($user, null !== $siteId ? (int) $siteId : null, $objectType, $status, $limit),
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
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($type)) {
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
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($type)) {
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
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($type)) {
			return $this->json(['error' => 'Publishable target not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->payload($request);

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->applyTransition($type, $targetId, $transition, $payload, $user),
		));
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
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($type)) {
			return $this->json(['error' => 'Publishable target not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->payload($request);
		$publishAt = $payload['publishAt'] ?? null;
		if (!is_string($publishAt) || '' === trim($publishAt)) {
			return $this->json(['error' => 'publishAt is required and must be an ISO-8601 datetime string'], Response::HTTP_BAD_REQUEST);
		}
		$unpublishAt = $payload['unpublishAt'] ?? null;
		if (null !== $unpublishAt && !is_string($unpublishAt)) {
			return $this->json(['error' => 'unpublishAt must be an ISO-8601 datetime string or null'], Response::HTTP_BAD_REQUEST);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->schedule($type, $targetId, trim($publishAt), null !== $unpublishAt && '' !== trim($unpublishAt) ? trim($unpublishAt) : null, $user),
		));
	}

	#[Route('/{type}/{id}/schedule', name: 'api_content_publishing_cancel_schedule', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function cancelSchedule(
		string $type,
		string $id,
		ContentPublishingManager $manager,
		ContentPublishingTypeRegistry $types,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($type)) {
			return $this->json(['error' => 'Publishable target not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->cancelSchedule($type, $targetId, $user),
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
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($type)) {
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
			return $this->json(['error' => $e->getMessage() ?: 'Forbidden'], Response::HTTP_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\LogicException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		} catch (OptimisticLockException) {
			return $this->json(['error' => 'Stale update: the publishing workflow state changed concurrently.'], Response::HTTP_CONFLICT);
		}
	}

	private function positiveInt(string $raw): ?int
	{
		$validated = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX]]);

		return false === $validated ? null : (int) $validated;
	}

	/** @return array<string,mixed> */
	private function payload(Request $request): array
	{
		$decoded = json_decode((string) $request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
