<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Reference\EntityImpactAnalyzer;
use iikiti\CMS\Content\Reference\EntityReferenceIndexer;
use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\ReferenceContributorRegistry;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\EntityReferenceRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin REST API for the Cross-Entity Dependency & Impact Graph.
 * Enforces site-scoped access via SiteAccessPolicy and per-type read authorization.
 */
#[AsController]
#[Route('/api/admin/references')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class EntityReferenceAdminController extends AppController
{
	/** @var list<string> */
	private const EDITOR_ROLES = ['ROLE_EDITOR', 'ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	/** @var list<string> */
	private const MANAGER_ROLES = ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	/** @var list<string> */
	private const VALID_ACTIONS = ['delete', 'unpublish', 'disable', 'archive', 'rename', 'inspect'];

	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly EntityImpactAnalyzer $impactAnalyzer,
		private readonly EntityReferenceRepository $repository,
		private readonly EntityReferenceIndexer $indexer,
		private readonly ReferenceContributorRegistry $registry,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?RoleHierarchyInterface $roleHierarchy = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/impact', name: 'api_admin_references_impact', methods: ['GET'])]
	public function impact(Request $request): JsonResponse
	{
		[$siteId, $user, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $user || null === $siteId) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}

		$targetType = EntityReferenceTypeAliases::normalize($request->query->getString('targetType'));
		$targetId = trim($request->query->getString('targetId'));
		$action = strtolower(trim($request->query->getString('action', 'inspect')));
		$limit = max(1, min(200, (int) $request->query->get('limit', '50')));
		$offset = max(0, (int) $request->query->get('offset', '0'));

		if ('' === $targetType || '' === $targetId || !in_array($targetType, $this->registry->getAllRegisteredTypes(), true)) {
			return $this->json(['error' => 'Valid targetType and targetId are required.'], Response::HTTP_BAD_REQUEST);
		}
		if (!in_array($action, self::VALID_ACTIONS, true)) {
			return $this->json(['error' => 'Invalid action parameter.'], Response::HTTP_BAD_REQUEST);
		}
		if (!$this->canReadType($user, $targetType)) {
			return $this->json(['error' => 'Access denied for this entity type.'], Response::HTTP_FORBIDDEN);
		}

		$crossSiteAdmin = $this->siteAccessPolicy->isGlobalAdmin($user) && '1' === $request->query->getString('allSites', '0');

		// Verify target exists within authorized scope before disclosing metadata or counts.
		$targetScopeSiteId = $crossSiteAdmin ? null : $siteId;
		$targetBatch = $this->registry->resolveBatch($targetType, [$targetId], $targetScopeSiteId);
		if (!isset($targetBatch[$targetId]) && 'internal_path' !== $targetType) {
			return $this->noStore($this->json(['error' => 'Target entity not found.'], Response::HTTP_NOT_FOUND));
		}

		$allowedTypes = $this->getAllowedTypes($user);
		$report = $this->impactAnalyzer->analyze($targetType, $targetId, $action, $siteId, $crossSiteAdmin, $limit, $offset, $allowedTypes);

		return $this->noStore($this->json($report->toArray()));
	}

	#[Route('/outgoing', name: 'api_admin_references_outgoing', methods: ['GET'])]
	public function outgoing(Request $request): JsonResponse
	{
		[$siteId, $user, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $user || null === $siteId) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}

		$sourceType = EntityReferenceTypeAliases::normalize($request->query->getString('sourceType'));
		$sourceId = trim($request->query->getString('sourceId'));
		$brokenOnly = in_array($request->query->getString('brokenOnly', '0'), ['1', 'true'], true);

		if ('' === $sourceType || '' === $sourceId || !in_array($sourceType, $this->registry->getAllRegisteredTypes(), true)) {
			return $this->json(['error' => 'Valid sourceType and sourceId are required.'], Response::HTTP_BAD_REQUEST);
		}
		if (!$this->canReadType($user, $sourceType)) {
			return $this->json(['error' => 'Access denied for this entity type.'], Response::HTTP_FORBIDDEN);
		}

		$isGlobal = $this->siteAccessPolicy->isGlobalAdmin($user);
		$sourceBatch = $this->registry->resolveBatch($sourceType, [$sourceId], $isGlobal ? null : $siteId);
		if (!isset($sourceBatch[$sourceId])) {
			return $this->noStore($this->json(['error' => 'Source entity not found.'], Response::HTTP_NOT_FOUND));
		}

		$allowedTypes = $this->getAllowedTypes($user);
		$rows = $this->repository->findOutgoing(
			$sourceType,
			$sourceId,
			$brokenOnly,
			$isGlobal ? null : $siteId,
			$allowedTypes,
		);

		return $this->noStore($this->json([
			'sourceType' => $sourceType,
			'sourceId' => $sourceId,
			'count' => count($rows),
			'brokenCount' => count(array_filter($rows, static fn (array $r): bool => (bool) ($r['is_broken'] ?? false))),
			'items' => array_map(static fn (array $r): array => [
				'targetType' => (string) $r['target_type'],
				'targetId' => (string) $r['target_id'],
				'targetKey' => isset($r['target_key']) ? (string) $r['target_key'] : null,
				'relationType' => (string) $r['relation_type'],
				'fieldPath' => (string) $r['field_path'],
				'isDraft' => (bool) $r['is_draft'],
				'isBroken' => (bool) $r['is_broken'],
				'brokenReason' => isset($r['broken_reason']) ? (string) $r['broken_reason'] : null,
				'updatedAt' => (string) $r['updated_at'],
			], $rows),
		]));
	}

	#[Route('/broken', name: 'api_admin_references_broken', methods: ['GET'])]
	public function broken(Request $request): JsonResponse
	{
		[$siteId, $user, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $user || null === $siteId) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}

		$sourceTypeRaw = trim($request->query->getString('sourceType'));
		$targetTypeRaw = trim($request->query->getString('targetType'));
		$reasonRaw = trim($request->query->getString('reason'));

		$sourceType = '' !== $sourceTypeRaw ? EntityReferenceTypeAliases::normalize($sourceTypeRaw) : null;
		$targetType = '' !== $targetTypeRaw ? EntityReferenceTypeAliases::normalize($targetTypeRaw) : null;
		$reason = '' !== $reasonRaw ? $reasonRaw : null;

		if (null !== $sourceType && !$this->canReadType($user, $sourceType)) {
			return $this->noStore($this->json(['error' => 'Access denied for this sourceType filter.'], Response::HTTP_FORBIDDEN));
		}
		if (null !== $targetType && !$this->canReadType($user, $targetType)) {
			return $this->noStore($this->json(['error' => 'Access denied for this targetType filter.'], Response::HTTP_FORBIDDEN));
		}

		$page = max(1, (int) $request->query->get('page', '1'));
		$limit = max(1, min(200, (int) $request->query->get('limit', '50')));
		$offset = ($page - 1) * $limit;
		$allowedTypes = $this->getAllowedTypes($user);

		$rows = $this->repository->findBroken($siteId, $sourceType, $targetType, $reason, $limit, $offset, $allowedTypes);
		$total = $this->repository->countBroken($siteId, $sourceType, $targetType, $reason, $allowedTypes);

		$idsByType = [];
		foreach ($rows as $row) {
			$st = (string) $row['source_type'];
			$idsByType[$st][] = (string) $row['source_id'];
		}
		$resolved = [];
		foreach ($idsByType as $type => $ids) {
			$resolved[$type] = $this->registry->resolveBatch($type, array_values(array_unique($ids)), $siteId);
		}

		$items = [];
		foreach ($rows as $row) {
			$st = (string) $row['source_type'];
			$sid = (string) $row['source_id'];
			if (!$this->canReadType($user, $st)) {
				continue;
			}
			$ref = $resolved[$st][$sid] ?? null;
			$items[] = [
				'id' => (int) $row['id'],
				'sourceType' => $st,
				'sourceId' => $sid,
				'sourceLabel' => null !== $ref ? $ref->label : sprintf('%s #%s', ucfirst(str_replace('_', ' ', $st)), $sid),
				'sourceAdminUrl' => $ref?->adminUrl,
				'targetType' => (string) $row['target_type'],
				'targetId' => (string) $row['target_id'],
				'targetKey' => isset($row['target_key']) ? (string) $row['target_key'] : null,
				'relationType' => (string) $row['relation_type'],
				'fieldPath' => (string) $row['field_path'],
				'isDraft' => (bool) $row['is_draft'],
				'brokenReason' => isset($row['broken_reason']) ? (string) $row['broken_reason'] : null,
				'updatedAt' => (string) $row['updated_at'],
			];
		}

		return $this->noStore($this->json([
			'siteId' => $siteId,
			'page' => $page,
			'limit' => $limit,
			'total' => $total,
			'items' => $items,
		]));
	}

	#[Route('/counts', name: 'api_admin_references_counts', methods: ['POST'])]
	public function counts(Request $request): JsonResponse
	{
		[$siteId, $user, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $user || null === $siteId) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}

		$payload = json_decode($request->getContent(), true);
		$rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
		if (count($rawItems) > 200) {
			return $this->json(['error' => 'Maximum 200 items per request.'], Response::HTTP_BAD_REQUEST);
		}

		$items = [];
		$seenKeys = [];
		$registered = $this->registry->getAllRegisteredTypes();
		foreach ($rawItems as $raw) {
			if (!is_array($raw)) {
				continue;
			}
			$type = EntityReferenceTypeAliases::normalize((string) ($raw['type'] ?? ''));
			$id = trim((string) ($raw['id'] ?? ''));
			if ('' === $type || '' === $id || !in_array($type, $registered, true)) {
				continue;
			}
			if (!$this->canReadType($user, $type)) {
				continue;
			}
			$dedupeKey = $type.':'.$id;
			if (isset($seenKeys[$dedupeKey])) {
				continue;
			}
			$seenKeys[$dedupeKey] = true;
			$items[] = ['type' => $type, 'id' => $id];
		}

		$counts = $this->repository->batchCounts($items, $siteId);

		// Include federated usage counts (deduplicated per item).
		foreach ($items as $item) {
			$federated = $this->registry->getFederatedProviders($item['type']);
			if ([] === $federated) {
				continue;
			}
			$key = $item['type'].':'.$item['id'];
			foreach ($federated as $provider) {
				$fedCounts = $provider->countInbound($item['type'], $item['id'], $siteId);
				$counts[$key]['usedByCount'] += $fedCounts['total'];
			}
		}

		return $this->noStore($this->json(['counts' => $counts]));
	}

	#[Route('/rebuild', name: 'api_admin_references_rebuild', methods: ['POST'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function rebuild(Request $request): JsonResponse
	{
		[$siteId, $user, $error] = $this->resolveAuthorizedSite($request, self::MANAGER_ROLES);
		if (null !== $error || null === $user || null === $siteId) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}

		$payload = json_decode($request->getContent(), true);
		$sourceTypeRaw = is_array($payload) && is_string($payload['sourceType'] ?? null) ? trim($payload['sourceType']) : '';
		$sourceType = '' !== $sourceTypeRaw ? EntityReferenceTypeAliases::normalize($sourceTypeRaw) : null;
		if (null !== $sourceType && !in_array($sourceType, $this->registry->getAllRegisteredTypes(), true)) {
			return $this->noStore($this->json(['error' => 'Invalid sourceType parameter.'], Response::HTTP_BAD_REQUEST));
		}

		$result = $this->indexer->rebuildAll($siteId, $sourceType);

		$this->auditRecorder->record(
			summary: sprintf('Rebuilt entity_references index for site #%d (%d sources).', $siteId, $result['sourcesProcessed']),
			action: 'references_rebuilt',
			objectType: 'entity_references',
			objectId: null,
			details: [
				'sourcesProcessed' => $result['sourcesProcessed'],
				'contributors' => $result['contributors'],
				'sourceType' => $sourceType,
			],
			siteId: $siteId,
		);

		return $this->noStore($this->json($result));
	}

	/**
	 * @param list<string> $roles
	 *
	 * @return array{0: ?int, 1: ?User, 2: ?JsonResponse}
	 */
	private function resolveAuthorizedSite(Request $request, array $roles): array
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return [null, null, $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED)];
		}

		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return [null, $user, $this->json(['error' => 'Active site context is required.'], Response::HTTP_BAD_REQUEST)];
		}

		$site = SiteRegistry::getCurrent();
		if (!$this->siteAccessPolicy->canManageSite($user, $site, $roles)) {
			return [null, $user, $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN)];
		}

		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return [null, $user, $this->noStore($this->json(['error' => 'Valid site context is required.'], Response::HTTP_BAD_REQUEST))];
		}

		return [$siteId, $user, null];
	}

	private function canReadType(User $user, string $type): bool
	{
		$normalized = EntityReferenceTypeAliases::normalize($type);
		$roles = $this->expandedRoles($user);

		return match ($normalized) {
			'pipeline', 'template', 'shell' => in_array('ROLE_ADMIN', $roles, true) || in_array('ROLE_SYSTEM', $roles, true) || in_array('ROLE_SUPER_ADMIN', $roles, true),
			'form' => in_array('ROLE_SITE_MANAGER', $roles, true) || in_array('ROLE_ADMIN', $roles, true) || in_array('ROLE_SYSTEM', $roles, true) || in_array('ROLE_SUPER_ADMIN', $roles, true),
			default => true,
		};
	}

	/**
	 * @return list<string>
	 */
	private function getAllowedTypes(User $user): array
	{
		return array_values(array_filter(
			$this->registry->getAllRegisteredTypes(),
			fn (string $t): bool => $this->canReadType($user, $t),
		));
	}

	/**
	 * @return list<string>
	 */
	private function expandedRoles(User $user): array
	{
		$raw = $user->getRoles();

		return null !== $this->roleHierarchy ?
			array_values(array_unique($this->roleHierarchy->getReachableRoleNames($raw))) :
			$raw;
	}

	private function noStore(JsonResponse $response): JsonResponse
	{
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}
}
