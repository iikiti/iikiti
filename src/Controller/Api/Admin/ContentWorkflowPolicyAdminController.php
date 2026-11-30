<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Content\Publishing\ContentWorkflowPolicyManager;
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
 * Per-site and per-object-type editorial workflow policy configuration API.
 */
#[AsController]
#[Route('/api/admin/workflows/content-policies', name: 'api_admin_workflows_content_policies_')]
#[IsGranted('ROLE_SITE_MANAGER')]
class ContentWorkflowPolicyAdminController extends AppController
{
	#[Route('', name: 'list', methods: ['GET'])]
	public function list(Request $request, ContentWorkflowPolicyManager $manager): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		$siteId = $this->resolveSiteId($request);

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->listForSite($user, $siteId),
		));
	}

	#[Route('/{objectType}', name: 'upsert', methods: ['PUT'], requirements: ['objectType' => '[a-zA-Z0-9_.*-]+'])]
	public function upsert(Request $request, string $objectType, ContentWorkflowPolicyManager $manager): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		$payload = $this->payload($request);
		$siteId = $this->resolveSiteId($request, $payload['siteId'] ?? null);

		$defaultDefId = $payload['defaultDefinitionId'] ?? null;
		if (!is_scalar($defaultDefId) || !ctype_digit((string) $defaultDefId) || (int) $defaultDefId <= 0) {
			return $this->json(['error' => 'defaultDefinitionId must be a positive integer'], Response::HTTP_BAD_REQUEST);
		}

		$allowedRaw = $payload['allowedDefinitionIds'] ?? [];
		if (!is_array($allowedRaw)) {
			return $this->json(['error' => 'allowedDefinitionIds must be an array of positive integers'], Response::HTTP_BAD_REQUEST);
		}
		$allowedIds = array_values(array_map(static fn (mixed $v): int => (int) $v, array_filter($allowedRaw, static fn (mixed $v): bool => is_scalar($v) && ctype_digit((string) $v) && (int) $v > 0)));
		$allowEditorSelection = (bool) ($payload['allowEditorSelection'] ?? true);

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->upsert($user, $siteId, $objectType, (int) $defaultDefId, $allowedIds, $allowEditorSelection),
		));
	}

	#[Route('/{objectType}', name: 'delete', methods: ['DELETE'], requirements: ['objectType' => '[a-zA-Z0-9_.*-]+'])]
	public function delete(Request $request, string $objectType, ContentWorkflowPolicyManager $manager): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		$siteId = $this->resolveSiteId($request);

		return $this->runGuarded(function () use ($manager, $user, $siteId, $objectType): JsonResponse {
			$manager->delete($user, $siteId, $objectType);

			return $this->json(['deleted' => true, 'siteId' => $siteId, 'objectType' => $objectType]);
		});
	}

	private function resolveSiteId(Request $request, mixed $bodySiteId = null): int
	{
		$raw = $bodySiteId ?? $request->query->get('siteId');
		if (null !== $raw && '' !== $raw && is_scalar($raw) && ctype_digit((string) $raw)) {
			return (int) $raw;
		}
		if (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			return (int) SiteRegistry::getCurrent()->getId();
		}

		return 0;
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
		}
	}

	/** @return array<string,mixed> */
	private function payload(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
