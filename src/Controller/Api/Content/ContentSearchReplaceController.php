<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Content;

use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Content\SearchReplace\SearchReplaceService;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Two-phase Search & Replace API that creates new revisions and never alters
 * older ones. Authenticated via X-AUTH-TOKEN and cataloged for MCP.
 */
#[AsController]
#[Route('/api/content/search-replace')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class ContentSearchReplaceController extends AppController
{
	#[Route('/preview', name: 'api_content_search_replace_preview', methods: ['POST'])]
	public function preview(
		Request $request,
		SearchReplaceService $service,
		RevisionTargetRegistry $targets,
		#[Autowire(service: 'limiter.content_search_replace')]
		?RateLimiterFactoryInterface $limiter = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null !== $limiter && !$limiter->create('sr_preview:'.$user->getId())->consume()->isAccepted()) {
			return $this->json(['error' => 'Too many search & replace requests'], Response::HTTP_TOO_MANY_REQUESTS);
		}
		$siteId = $this->currentSiteId();
		if (null === $siteId) {
			return $this->json(['error' => 'No active site'], Response::HTTP_BAD_REQUEST);
		}

		$payload = $this->payload($request);
		$search = $payload['search'] ?? null;
		if (!is_string($search) || '' === $search) {
			return $this->json(['error' => 'Search query must be a non-empty string'], Response::HTTP_BAD_REQUEST);
		}

		$targetType = isset($payload['targetType']) && is_string($payload['targetType']) && '' !== $payload['targetType'] ?
			$payload['targetType'] :
			null;
		$targetId = null;
		if (null !== $targetType) {
			if (null === $targets->get($targetType)) {
				return $this->json(['error' => 'Invalid targetType'], Response::HTTP_BAD_REQUEST);
			}
			$rawId = $payload['targetId'] ?? null;
			$validatedId = (is_int($rawId) || is_string($rawId)) ?
				filter_var((string) $rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX]]) :
				false;
			if (false === $validatedId) {
				return $this->json(['error' => 'targetId must be a positive integer when targetType is set'], Response::HTTP_BAD_REQUEST);
			}
			$targetId = $validatedId;
		}

		$locales = null;
		if (is_array($payload['locales'] ?? null)) {
			$locales = array_values(array_filter($payload['locales'], static fn (mixed $v): bool => is_string($v) && '' !== $v));
		}

		$offset = is_int($payload['offset'] ?? null) ? max(0, $payload['offset']) : 0;
		$limit = is_int($payload['limit'] ?? null) ? max(1, min(500, $payload['limit'])) : 100;

		try {
			return $this->json($service->preview(
				$user,
				$siteId,
				$search,
				(bool) ($payload['regex'] ?? false),
				(bool) ($payload['caseSensitive'] ?? false),
				(bool) ($payload['wholeWord'] ?? false),
				$locales,
				$targetType,
				$targetId,
				$offset,
				$limit,
			));
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	#[Route('/apply', name: 'api_content_search_replace_apply', methods: ['POST'])]
	public function apply(
		Request $request,
		SearchReplaceService $service,
		#[Autowire(service: 'limiter.content_search_replace')]
		?RateLimiterFactoryInterface $limiter = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null !== $limiter && !$limiter->create('sr_apply:'.$user->getId())->consume()->isAccepted()) {
			return $this->json(['error' => 'Too many search & replace requests'], Response::HTTP_TOO_MANY_REQUESTS);
		}
		$siteId = $this->currentSiteId();
		if (null === $siteId) {
			return $this->json(['error' => 'No active site'], Response::HTTP_BAD_REQUEST);
		}

		$payload = $this->payload($request);
		$previewId = $payload['previewId'] ?? null;
		$replacement = $payload['replacement'] ?? null;
		$selection = $payload['selection'] ?? 'all';
		$note = $payload['note'] ?? null;
		if (!is_string($previewId) || '' === $previewId || !is_string($replacement)) {
			return $this->json(['error' => 'previewId and replacement are required'], Response::HTTP_BAD_REQUEST);
		}
		if ('all' !== $selection && !is_array($selection)) {
			return $this->json(['error' => 'selection must be "all" or a list of matchIds'], Response::HTTP_BAD_REQUEST);
		}
		if (is_array($selection)) {
			$selection = array_values(array_filter($selection, static fn (mixed $v): bool => is_string($v) && '' !== $v));
		}
		if (null !== $note && !is_string($note)) {
			return $this->json(['error' => 'note must be a string'], Response::HTTP_BAD_REQUEST);
		}

		try {
			return $this->json($service->apply(
				$user,
				$siteId,
				$previewId,
				$selection,
				$replacement,
				$note,
				(bool) ($payload['publish'] ?? false),
			));
		} catch (NotFoundHttpException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	#[Route('/{runId}', name: 'api_content_search_replace_status', methods: ['GET'], requirements: ['runId' => '[a-f0-9]{32}'])]
	public function status(string $runId, SearchReplaceService $service, ?SiteAccessPolicy $siteAccessPolicy = null): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		$isGlobalAdmin = null !== $siteAccessPolicy && $siteAccessPolicy->isGlobalAdmin($user);

		try {
			return $this->json($service->getRunStatus($runId, $user, $isGlobalAdmin));
		} catch (NotFoundHttpException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
	}

	private function currentSiteId(): ?int
	{
		return SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ?
			(int) SiteRegistry::getCurrent()->getId() :
			null;
	}

	/** @return array<string,mixed> */
	private function payload(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
