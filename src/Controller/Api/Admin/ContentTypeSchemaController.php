<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Content\SchemaEvolution\ContentTypeSchemaEvolutionService;
use iikiti\CMS\Content\SchemaEvolution\ContentTypeSchemaLockedException;
use iikiti\CMS\Content\SchemaEvolution\SchemaDriftChecker;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_EDITOR')]
class ContentTypeSchemaController extends AppController
{
	#[Route('/api/admin/content-types/{id}/schema/dry-run', name: 'api_admin_content_types_schema_dry_run', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function dryRun(
		int $id,
		Request $request,
		ContentTypeDefinitionRepository $repo,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		ContentTypeSchemaEvolutionService $schemaEvolution,
	): JsonResponse {
		$user = $this->getUser();
		$ct = $this->loadReadable($repo, $id);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'write', $ct)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $ct->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can modify global content types.'], Response::HTTP_FORBIDDEN);
		}

		$rawBody = $request->getContent();
		if (strlen($rawBody) > 262_144) {
			return $this->json(['error' => 'Payload exceeds 256 KiB limit.'], Response::HTTP_BAD_REQUEST);
		}
		$payload = json_decode($rawBody, true);
		if (!is_array($payload) || !is_array($payload['fields'] ?? null)) {
			return $this->json(['error' => 'Invalid JSON payload: "fields" array is required.'], Response::HTTP_BAD_REQUEST);
		}

		$operations = is_array($payload['operations'] ?? null) ? $payload['operations'] : [];
		$expectedVersion = is_numeric($payload['expectedSchemaVersion'] ?? null) ? (int) $payload['expectedSchemaVersion'] : null;
		$rewriteReferences = is_string($payload['rewriteReferences'] ?? null) ? strtolower(trim($payload['rewriteReferences'])) : 'none';

		try {
			$report = $schemaEvolution->dryRun($ct, $payload['fields'], $operations, (int) ($user->getId() ?? 0), $expectedVersion, $rewriteReferences);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage(), 'code' => 'schema_version_conflict'], Response::HTTP_CONFLICT);
		}

		return $this->json($report->toArray());
	}

	#[Route('/api/admin/content-types/{id}/schema/check', name: 'api_admin_content_types_schema_check', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function checkDrift(
		int $id,
		ContentTypeDefinitionRepository $repo,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		SchemaDriftChecker $driftChecker,
	): JsonResponse {
		$user = $this->getUser();
		$ct = $this->loadReadable($repo, $id);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'read', $ct)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $ct->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can run drift checks on global content types.'], Response::HTTP_FORBIDDEN);
		}

		return $this->json($driftChecker->check($ct));
	}

	#[Route('/api/admin/content-types/{id}/schema-migrations', name: 'api_admin_content_types_schema_migrations_list', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function listMigrations(
		int $id,
		ContentTypeDefinitionRepository $repo,
		PermissionChecker $permissionChecker,
		ContentTypeSchemaEvolutionService $schemaEvolution,
	): JsonResponse {
		$user = $this->getUser();
		$ct = $this->loadReadable($repo, $id);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'read', $ct)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		return $this->json(['items' => $schemaEvolution->listRuns($id)]);
	}

	#[Route('/api/admin/content-types/{id}/schema-migrations/{runId}', name: 'api_admin_content_types_schema_migrations_get', requirements: ['id' => '\d+', 'runId' => '\d+'], methods: ['GET'])]
	public function getMigration(
		int $id,
		int $runId,
		ContentTypeDefinitionRepository $repo,
		PermissionChecker $permissionChecker,
		ContentTypeSchemaEvolutionService $schemaEvolution,
	): JsonResponse {
		$user = $this->getUser();
		$ct = $this->loadReadable($repo, $id);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'read', $ct)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$run = $schemaEvolution->getRun($id, $runId);
		if (null === $run) {
			return $this->json(['error' => 'Schema migration run not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->json($run);
	}

	#[Route('/api/admin/content-types/{id}/schema-migrations/{runId}/cancel', name: 'api_admin_content_types_schema_migrations_cancel', requirements: ['id' => '\d+', 'runId' => '\d+'], methods: ['POST'])]
	public function cancelMigration(
		int $id,
		int $runId,
		ContentTypeDefinitionRepository $repo,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		ContentTypeSchemaEvolutionService $schemaEvolution,
	): JsonResponse {
		$user = $this->getUser();
		$ct = $this->loadReadable($repo, $id);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'write', $ct)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $ct->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can modify global content types.'], Response::HTTP_FORBIDDEN);
		}

		try {
			$schemaEvolution->cancel($ct, $runId, (int) ($user->getId() ?? 0), 'user');
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json(['ok' => true, 'cancelled' => $runId]);
	}

	#[Route('/api/admin/content-types/{id}/schema-migrations/{runId}/restore', name: 'api_admin_content_types_schema_migrations_restore', requirements: ['id' => '\d+', 'runId' => '\d+'], methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function restoreMigration(
		int $id,
		int $runId,
		Request $request,
		ContentTypeDefinitionRepository $repo,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		ContentTypeSchemaEvolutionService $schemaEvolution,
	): JsonResponse {
		$user = $this->getUser();
		$ct = $this->loadReadable($repo, $id);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'delete', $ct)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $ct->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can restore global content types.'], Response::HTTP_FORBIDDEN);
		}

		$payload = '' !== trim($request->getContent()) ? json_decode($request->getContent(), true) : [];
		$impactToken = is_array($payload) && is_string($payload['impactToken'] ?? null) ? $payload['impactToken'] : null;

		try {
			$result = $schemaEvolution->restore($ct, $runId, (int) ($user->getId() ?? 0), 'user', $impactToken);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		} catch (ContentTypeSchemaLockedException $e) {
			return $this->json(['error' => $e->getMessage(), 'code' => 'schema_locked', 'activeRunId' => $e->activeRunId], Response::HTTP_LOCKED);
		}

		if ('confirmation_required' === ($result['mode'] ?? null)) {
			return $this->json([
				'error' => 'Restore requires confirmation.',
				'code' => 'schema_restore_confirmation_required',
				'runId' => $result['runId'],
				'modifiedSinceRun' => $result['modifiedSinceRun'],
				'impactToken' => $result['impactToken'],
			], Response::HTTP_CONFLICT);
		}

		return $this->json($result);
	}

	private function loadReadable(ContentTypeDefinitionRepository $repo, int $id): ?ContentTypeDefinition
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$ct = $repo->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$ct instanceof ContentTypeDefinition || (0 !== (int) $ct->getSiteId() && (int) $ct->getSiteId() !== $siteId)) {
			return null;
		}

		return $ct;
	}
}
