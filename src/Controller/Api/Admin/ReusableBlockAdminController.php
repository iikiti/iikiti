<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use iikiti\CMS\Content\Reference\ImpactGuardService;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ReusableBlockRepository;
use iikiti\CMS\Repository\ReusableBlockUsageRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\CMS\Web\BlockEditor\Reusable\ReusableBlockService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin API for managing {@see ReusableBlock} entries (Synced Components & Starter Patterns).
 */
#[AsController]
#[IsGranted('ROLE_EDITOR')]
class ReusableBlockAdminController extends AppController
{
	#[Route('/api/admin/reusable-blocks', name: 'api_admin_reusable_blocks_list', methods: ['GET'])]
	public function list(
		Request $request,
		ReusableBlockRepository $repository,
		ReusableBlockUsageRepository $usages,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->can($user, $permissionChecker, 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$siteId = $this->currentSiteId();
		$kind = $request->query->get('kind');
		$category = $request->query->get('category');
		$search = $request->query->get('q');
		$page = max(1, $request->query->getInt('page', 1));
		$itemsPerPage = min(100, max(1, $request->query->getInt('itemsPerPage', 50)));

		$allItems = $repository->findAvailableForSite(
			$siteId,
			is_string($kind) ? $kind : null,
			is_string($category) ? $category : null,
			is_string($search) ? $search : null,
		);
		$total = count($allItems);
		$items = array_slice($allItems, ($page - 1) * $itemsPerPage, $itemsPerPage);
		$ids = array_values(array_filter(array_map(static fn (ReusableBlock $b): int => (int) ($b->getId() ?? 0), $items), static fn (int $id): bool => 0 !== $id));
		$filterSiteId = $siteAccessPolicy->isGlobalAdmin($user) ? null : $siteId;
		$counts = $usages->countDistinctContextsByBlockIds($ids, $filterSiteId);

		$out = [];
		foreach ($items as $item) {
			$id = (int) ($item->getId() ?? 0);
			$out[] = $this->serialize($item, $counts[$id] ?? 0);
		}

		return $this->json([
			'items' => $out,
			'total' => $total,
			'totalItems' => $total,
			'page' => $page,
			'itemsPerPage' => $itemsPerPage,
		]);
	}

	#[Route('/api/admin/reusable-blocks/{id}', name: 'api_admin_reusable_blocks_get', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function getOne(
		int $id,
		ReusableBlockRepository $repository,
		ReusableBlockUsageRepository $usages,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->can($user, $permissionChecker, 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$block = $this->loadReadable($repository, $id);
		if (!$block instanceof ReusableBlock) {
			return $this->json(['error' => 'Reusable block not found'], Response::HTTP_NOT_FOUND);
		}

		$filterSiteId = $siteAccessPolicy->isGlobalAdmin($user) ? null : $this->currentSiteId();
		$count = $usages->countDistinctContextsByBlockIds([$id], $filterSiteId)[$id] ?? 0;

		return $this->json($this->serialize($block, $count, true));
	}

	#[Route('/api/admin/reusable-blocks', name: 'api_admin_reusable_blocks_create', methods: ['POST'])]
	public function create(
		Request $request,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		ReusableBlockService $service,
		?AuditRecorder $auditRecorder = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->can($user, $permissionChecker, 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		$scope = (string) ($payload['scope'] ?? 'site');
		$siteId = 'global' === $scope ? 0 : $this->currentSiteId();
		if (0 === $siteId && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can create global reusable blocks.'], Response::HTTP_FORBIDDEN);
		}

		$nodes = $payload['nodes'] ?? $payload['node'] ?? [['id' => 'blk_'.bin2hex(random_bytes(6)), 'type' => 'container', 'content' => [], 'style' => ['base' => ['layout' => 'block']], 'children' => []]];
		if (!is_array($nodes)) {
			return $this->json(['error' => 'Invalid nodes payload'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$block = $service->createFromSubtree(
				(string) ($payload['title'] ?? ''),
				(string) ($payload['kind'] ?? ReusableBlock::KIND_SYNCED),
				$nodes,
				$siteId,
				$user,
				is_string($payload['category'] ?? null) ? $payload['category'] : null,
				is_string($payload['description'] ?? null) ? $payload['description'] : null,
				(bool) ($payload['publish'] ?? false) && $this->can($user, $permissionChecker, 'publish'),
			);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		$auditRecorder?->record(
			summary: sprintf('Created reusable block "%s" (#%d)', $block->getTitle(), (int) $block->getId()),
			action: 'created',
			objectType: 'ReusableBlock',
			objectId: (int) $block->getId(),
		);

		return $this->json($this->serialize($block, 0, true), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/reusable-blocks/{id}', name: 'api_admin_reusable_blocks_update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
	public function update(
		int $id,
		Request $request,
		ReusableBlockRepository $repository,
		ReusableBlockUsageRepository $usages,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		EntityManagerInterface $entityManager,
		?AuditRecorder $auditRecorder = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->can($user, $permissionChecker, 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$block = $this->loadReadable($repository, $id);
		if (!$block instanceof ReusableBlock) {
			return $this->json(['error' => 'Reusable block not found'], Response::HTTP_NOT_FOUND);
		}
		if (0 === (int) $block->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can modify global reusable blocks.'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		if (array_key_exists('title', $payload) && is_string($payload['title'])) {
			$title = trim($payload['title']);
			if ('' === $title || mb_strlen($title) > 255) {
				return $this->json(['error' => 'Title must be between 1 and 255 characters.'], Response::HTTP_BAD_REQUEST);
			}
			$block->setTitle($title);
		}
		if (array_key_exists('category', $payload)) {
			$block->setCategory(is_string($payload['category']) ? $payload['category'] : null);
		}
		if (array_key_exists('description', $payload)) {
			$block->setDescription(is_string($payload['description']) ? $payload['description'] : null);
		}

		$entityManager->persist($block);
		$entityManager->flush();

		$auditRecorder?->record(
			summary: sprintf('Updated reusable block #%d', $id),
			action: 'updated',
			objectType: 'ReusableBlock',
			objectId: $id,
		);

		$filterSiteId = $siteAccessPolicy->isGlobalAdmin($user) ? null : $this->currentSiteId();
		$count = $usages->countDistinctContextsByBlockIds([$id], $filterSiteId)[$id] ?? 0;

		return $this->json($this->serialize($block, $count, true));
	}

	#[Route('/api/admin/reusable-blocks/{id}', name: 'api_admin_reusable_blocks_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function delete(
		int $id,
		Request $request,
		ReusableBlockRepository $repository,
		ReusableBlockUsageRepository $usages,
		ReusableBlockService $service,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		EntityManagerInterface $entityManager,
		?RenderedFragmentCache $renderedFragmentCache = null,
		?AuditRecorder $auditRecorder = null,
		?ImpactGuardService $impactGuard = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->can($user, $permissionChecker, 'delete')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$block = $this->loadReadable($repository, $id);
		if (!$block instanceof ReusableBlock) {
			return $this->json(['error' => 'Reusable block not found'], Response::HTTP_NOT_FOUND);
		}
		if (0 === (int) $block->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can delete global reusable blocks.'], Response::HTTP_FORBIDDEN);
		}

		$detach = in_array($request->query->getString('detach', '0'), ['1', 'true'], true);
		$force = in_array($request->query->getString('force', '0'), ['1', 'true'], true);
		$filterSiteId = 0 === (int) $block->getSiteId() ? null : (int) $block->getSiteId();
		$existing = $usages->findByReusableBlockId($id, $filterSiteId);

		// Check non-federated entity_references BEFORE detaching synced usages so
		// a 409 Conflict never leaves pages/templates irreversibly detached.
		if (null !== $impactGuard && (!$detach || !$force)) {
			$crossSiteAdmin = 0 === (int) $block->getSiteId() && $siteAccessPolicy->isGlobalAdmin($user);
			if (!$detach && [] !== $existing && !$force) {
				return $this->json([
					'error' => 'Reusable block is still referenced in active content. Pass ?detach=1 to detach usages before deleting.',
					'usages' => array_map(static fn ($u): array => [
						'contextType' => $u->getContextType(),
						'contextId' => (int) $u->getContextId(),
						'isDraft' => $u->isDraft(),
						'blockPath' => $u->getBlockPath(),
					], $existing),
				], Response::HTTP_CONFLICT);
			}
			try {
				$impactGuard->assertCanProceed(
					'reusable_block',
					(string) $id,
					'delete',
					(int) $block->getSiteId(),
					$force,
					$user,
					crossSiteAdmin: $crossSiteAdmin,
				);
			} catch (EntityImpactConflictException $e) {
				// When detach=1 is requested without force=1, block only if
				// non-federated entity_references edges remain.
				$hasNonFederatedLive = false;
				foreach ($e->report->items as $item) {
					if (true !== ($item['federated'] ?? false) && true !== ($item['isDraft'] ?? false)) {
						$hasNonFederatedLive = true;
						break;
					}
				}
				if (!$detach || $hasNonFederatedLive) {
					return $this->json($e->toResponsePayload(), Response::HTTP_CONFLICT);
				}
			}
		} elseif ([] !== $existing && !$detach && !$force) {
			return $this->json([
				'error' => 'Reusable block is still referenced in active content. Pass ?detach=1 to detach usages before deleting.',
				'usages' => array_map(static fn ($u): array => [
					'contextType' => $u->getContextType(),
					'contextId' => (int) $u->getContextId(),
					'isDraft' => $u->isDraft(),
					'blockPath' => $u->getBlockPath(),
				], $existing),
			], Response::HTTP_CONFLICT);
		}

		if ([] !== $existing && $detach) {
			$service->detachAllUsages($block, $filterSiteId);
		}

		if (null !== $impactGuard && $force) {
			$impactGuard->assertCanProceed(
				'reusable_block',
				(string) $id,
				'delete',
				(int) $block->getSiteId(),
				true,
				$user,
				crossSiteAdmin: 0 === (int) $block->getSiteId() && $siteAccessPolicy->isGlobalAdmin($user),
			);
		}

		$entityManager->remove($block);
		$entityManager->flush();
		$renderedFragmentCache?->invalidateTags([new CacheTag('')->object($id), CacheTag::legacyReusableBlock($id)]);

		$auditRecorder?->record(
			summary: sprintf('Deleted reusable block #%d', $id),
			action: 'deleted',
			objectType: 'ReusableBlock',
			objectId: $id,
		);

		return $this->json(['deleted' => true, 'id' => $id]);
	}

	#[Route('/api/admin/reusable-blocks/{id}/usages', name: 'api_admin_reusable_blocks_usages', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function usages(
		int $id,
		ReusableBlockRepository $repository,
		ReusableBlockUsageRepository $usages,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->can($user, $permissionChecker, 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$block = $this->loadReadable($repository, $id);
		if (!$block instanceof ReusableBlock) {
			return $this->json(['error' => 'Reusable block not found'], Response::HTTP_NOT_FOUND);
		}

		$filterSiteId = $siteAccessPolicy->isGlobalAdmin($user) ? null : $this->currentSiteId();
		$rows = $usages->findByReusableBlockId($id, $filterSiteId);

		return $this->json([
			'items' => array_map(static fn ($u): array => [
				'contextType' => $u->getContextType(),
				'contextId' => (int) $u->getContextId(),
				'siteId' => (int) $u->getSiteId(),
				'isDraft' => $u->isDraft(),
				'blockPath' => $u->getBlockPath(),
			], $rows),
		]);
	}

	#[Route('/api/admin/reusable-blocks/{id}/clone', name: 'api_admin_reusable_blocks_clone', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function cloneBlock(
		int $id,
		Request $request,
		ReusableBlockRepository $repository,
		ReusableBlockService $service,
		PermissionChecker $permissionChecker,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->can($user, $permissionChecker, 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$block = $this->loadReadable($repository, $id);
		if (!$block instanceof ReusableBlock) {
			return $this->json(['error' => 'Reusable block not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = json_decode($request->getContent(), true);
		$title = is_array($payload) && is_string($payload['title'] ?? null) ? $payload['title'] : null;
		try {
			$cloned = $service->cloneBlock($block, $this->currentSiteId(), $user, $title);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		return $this->json($this->serialize($cloned, 0, true), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/reusable-blocks/{id}/publish', name: 'api_admin_reusable_blocks_publish', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function publishBlock(
		int $id,
		ReusableBlockRepository $repository,
		ReusableBlockUsageRepository $usages,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		EntityManagerInterface $entityManager,
		?ContentPublishingManager $publishingManager = null,
		?RenderedFragmentCache $renderedFragmentCache = null,
		?AuditRecorder $auditRecorder = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->can($user, $permissionChecker, 'publish')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$block = $this->loadReadable($repository, $id);
		if (!$block instanceof ReusableBlock) {
			return $this->json(['error' => 'Reusable block not found'], Response::HTTP_NOT_FOUND);
		}
		if (0 === (int) $block->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can publish global reusable blocks.'], Response::HTTP_FORBIDDEN);
		}

		if (null !== $publishingManager) {
			$outcome = $publishingManager->requestPublish('reusable_block', $id, $user);
			if (!$outcome['ok'] || ($outcome['workflowRequired'] ?? false)) {
				return $this->json($outcome, $outcome['status'] ?? Response::HTTP_CONFLICT);
			}
		}

		$draft = $block->getBlocksDraft() ?? $block->getBlocks() ?? ['main' => []];
		$block->setBlocks($draft);
		$block->setIsPublished(true);
		$block->setPublishState('published');
		$entityManager->persist($block);
		$entityManager->flush();
		$renderedFragmentCache?->invalidateTags([new CacheTag('')->object($id), CacheTag::legacyReusableBlock($id)]);

		$auditRecorder?->record(
			summary: sprintf('Published reusable block #%d', $id),
			action: 'reusable_block_published',
			objectType: 'ReusableBlock',
			objectId: $id,
		);

		$filterSiteId = $siteAccessPolicy->isGlobalAdmin($user) ? null : $this->currentSiteId();
		$count = $usages->countDistinctContextsByBlockIds([$id], $filterSiteId)[$id] ?? 0;

		return $this->json($this->serialize($block, $count, true));
	}

	#[Route('/api/admin/reusable-blocks/{id}/unpublish', name: 'api_admin_reusable_blocks_unpublish', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function unpublishBlock(
		int $id,
		ReusableBlockRepository $repository,
		ReusableBlockUsageRepository $usages,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		EntityManagerInterface $entityManager,
		?ContentPublishingManager $publishingManager = null,
		?RenderedFragmentCache $renderedFragmentCache = null,
		?AuditRecorder $auditRecorder = null,
		?Request $request = null,
		?ImpactGuardService $impactGuard = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->can($user, $permissionChecker, 'publish')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$block = $this->loadReadable($repository, $id);
		if (!$block instanceof ReusableBlock) {
			return $this->json(['error' => 'Reusable block not found'], Response::HTTP_NOT_FOUND);
		}
		if (0 === (int) $block->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can unpublish global reusable blocks.'], Response::HTTP_FORBIDDEN);
		}

		if (null !== $impactGuard) {
			$force = null !== $request && in_array($request->query->getString('force', '0'), ['1', 'true'], true);
			try {
				$impactGuard->assertCanProceed(
					'reusable_block',
					(string) $id,
					'unpublish',
					(int) $block->getSiteId(),
					$force,
					$user,
					crossSiteAdmin: 0 === (int) $block->getSiteId() && $siteAccessPolicy->isGlobalAdmin($user),
				);
			} catch (EntityImpactConflictException $e) {
				return $this->json($e->toResponsePayload(), Response::HTTP_CONFLICT);
			}
		}

		if (null !== $publishingManager) {
			try {
				$publishingManager->applyTransition('reusable_block', $id, 'unpublish', [], $user);
			} catch (\Throwable $e) {
				return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
			}
		}

		$block->setIsPublished(false);
		$block->setPublishState('draft');
		$entityManager->persist($block);
		$entityManager->flush();
		$renderedFragmentCache?->invalidateTags([new CacheTag('')->object($id), CacheTag::legacyReusableBlock($id)]);

		$auditRecorder?->record(
			summary: sprintf('Unpublished reusable block #%d', $id),
			action: 'reusable_block_unpublished',
			objectType: 'ReusableBlock',
			objectId: $id,
		);

		$filterSiteId = $siteAccessPolicy->isGlobalAdmin($user) ? null : $this->currentSiteId();
		$count = $usages->countDistinctContextsByBlockIds([$id], $filterSiteId)[$id] ?? 0;

		return $this->json($this->serialize($block, $count, true));
	}

	#[Route('/api/admin/reusable-blocks/{id}/convert', name: 'api_admin_reusable_blocks_convert', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function convert(
		int $id,
		Request $request,
		ReusableBlockRepository $repository,
		ReusableBlockUsageRepository $usages,
		ReusableBlockService $service,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->can($user, $permissionChecker, 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$block = $this->loadReadable($repository, $id);
		if (!$block instanceof ReusableBlock) {
			return $this->json(['error' => 'Reusable block not found'], Response::HTTP_NOT_FOUND);
		}
		if (0 === (int) $block->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can modify global reusable blocks.'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		$targetKind = is_array($payload) && is_string($payload['kind'] ?? null) ? $payload['kind'] : '';
		$detachFirst = is_array($payload) && (bool) ($payload['detach'] ?? false);

		try {
			$updated = $service->convertKind($block, $targetKind, $detachFirst);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		$filterSiteId = $siteAccessPolicy->isGlobalAdmin($user) ? null : $this->currentSiteId();
		$count = $usages->countDistinctContextsByBlockIds([$id], $filterSiteId)[$id] ?? 0;

		return $this->json($this->serialize($updated, $count, true));
	}

	private function loadReadable(ReusableBlockRepository $repository, int $id): ?ReusableBlock
	{
		$block = $repository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$block instanceof ReusableBlock) {
			return null;
		}
		$siteId = $this->currentSiteId();
		$blockSiteId = (int) $block->getSiteId();
		if (0 !== $blockSiteId && $blockSiteId !== $siteId) {
			return null;
		}

		return $block;
	}

	private function can(User $user, PermissionChecker $permissionChecker, string $action): bool
	{
		return $permissionChecker->canAccess($user, 'ReusableBlock', $action) ||
			$permissionChecker->canAccess($user, 'Template', $action);
	}

	private function currentSiteId(): int
	{
		return SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function serialize(ReusableBlock $block, int $usageCount, bool $includeTree = false): array
	{
		$data = [
			'id' => (int) $block->getId(),
			'title' => $block->getTitle(),
			'description' => $block->getDescription(),
			'kind' => $block->getKind(),
			'slug' => $block->getSlug(),
			'category' => $block->getCategory() ?? 'general',
			'rootType' => $block->getRootType(),
			'siteId' => (int) $block->getSiteId(),
			'isGlobal' => 0 === (int) $block->getSiteId(),
			'isPublished' => (bool) $block->isPublished(),
			'publishState' => $block->getPublishState() ?? 'draft',
			'usageCount' => $usageCount,
			'editorUrl' => '/_editor/reusable-blocks/'.$block->getId(),
			'createdDate' => $block->getCreatedDate()?->format(\DateTimeInterface::ATOM),
		];
		if ($includeTree) {
			$data['blocks'] = $block->getBlocksDraft() ?? $block->getBlocks() ?? ['main' => []];
		}

		return $data;
	}
}
