<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Workflow\Recommendation\WorkflowRecommendationManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Plugin workflow & editorial policy recommendation management API.
 */
#[AsController]
#[Route('/api/admin/workflows/recommendations', name: 'api_admin_workflows_recommendations_')]
#[IsGranted('ROLE_SITE_MANAGER')]
class WorkflowRecommendationAdminController extends AppController
{
	#[Route('', name: 'list', methods: ['GET'])]
	public function list(Request $request, SiteRepository $sites, WorkflowRecommendationManager $manager): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		$site = $this->resolveSite($request, $sites);

		return $this->runGuarded(fn (): JsonResponse => $this->json([
			'siteId' => $site?->getId(),
			'recommendations' => $manager->listForSite($user, $site),
		]));
	}

	#[Route('/{pluginSlug}/{key}/apply', name: 'apply', methods: ['POST'], requirements: ['pluginSlug' => '[a-zA-Z0-9._-]+', 'key' => '[a-zA-Z0-9._-]+'])]
	public function apply(
		Request $request,
		string $pluginSlug,
		string $key,
		SiteRepository $sites,
		WorkflowRecommendationManager $manager,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		$payload = $this->payload($request);
		$site = $this->resolveSite($request, $sites, $payload['siteId'] ?? null);
		if (!$site instanceof Site) {
			return $this->json(['error' => 'A valid siteId is required to apply a recommendation.'], Response::HTTP_BAD_REQUEST);
		}
		$forkIfShared = (bool) ($payload['forkIfShared'] ?? false);

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->apply($user, $site, $pluginSlug, $key, $forkIfShared),
		));
	}

	#[Route('/{pluginSlug}/{key}/dismiss', name: 'dismiss', methods: ['POST'], requirements: ['pluginSlug' => '[a-zA-Z0-9._-]+', 'key' => '[a-zA-Z0-9._-]+'])]
	public function dismiss(
		Request $request,
		string $pluginSlug,
		string $key,
		SiteRepository $sites,
		WorkflowRecommendationManager $manager,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		$payload = $this->payload($request);
		$site = $this->resolveSite($request, $sites, $payload['siteId'] ?? null);
		if (!$site instanceof Site) {
			return $this->json(['error' => 'A valid siteId is required to dismiss a recommendation.'], Response::HTTP_BAD_REQUEST);
		}

		return $this->runGuarded(function () use ($manager, $user, $site, $pluginSlug, $key): JsonResponse {
			$manager->dismiss($user, $site, $pluginSlug, $key);

			return $this->json(['dismissed' => true, 'pluginSlug' => $pluginSlug, 'key' => $key, 'siteId' => $site->getId()]);
		});
	}

	private function resolveSite(Request $request, SiteRepository $sites, mixed $bodySiteId = null): ?Site
	{
		$raw = $bodySiteId ?? $request->query->get('siteId');
		if (null !== $raw && '' !== $raw && is_scalar($raw) && ctype_digit((string) $raw) && (int) $raw > 0) {
			return $sites->find((int) $raw);
		}
		if (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			return SiteRegistry::getCurrent();
		}

		return null;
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
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\LogicException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}
	}

	/** @return array<string,mixed> */
	private function payload(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
