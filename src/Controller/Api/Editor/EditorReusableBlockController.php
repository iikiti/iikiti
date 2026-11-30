<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Editor;

use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ReusableBlockRepository;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Reusable\ReusableBlockService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Editor-facing API for browsing, creating, and expanding Synced Components
 * and Starter Patterns directly from the front-end block editor.
 */
#[AsController]
class EditorReusableBlockController extends AppController
{
	#[Route('/api/editor/reusable-blocks', name: 'api_editor_reusable_blocks_list', methods: ['GET'])]
	public function list(
		Request $request,
		PermissionChecker $permissionChecker,
		ReusableBlockRepository $repository,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->canRead($user, $permissionChecker)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$siteId = $this->currentSiteId();
		$kind = $request->query->get('kind');
		$category = $request->query->get('category');
		$search = $request->query->get('q');

		$items = $repository->findAvailableForSite(
			$siteId,
			is_string($kind) ? $kind : null,
			is_string($category) ? $category : null,
			is_string($search) ? $search : null,
		);

		$out = [];
		foreach ($items as $item) {
			$tree = $item->getBlocksDraft() ?? $item->getBlocks() ?? [];
			$out[] = [
				'id' => (int) $item->getId(),
				'title' => $item->getTitle(),
				'description' => $item->getDescription(),
				'kind' => $item->getKind(),
				'category' => $item->getCategory() ?? 'general',
				'rootType' => $item->getRootType(),
				'siteId' => (int) $item->getSiteId(),
				'isGlobal' => 0 === (int) $item->getSiteId(),
				'isPublished' => (bool) $item->isPublished(),
				'nodes' => $item->isPattern() ? ($tree['main'] ?? []) : null,
			];
		}

		return $this->json(['items' => $out]);
	}

	#[Route('/api/editor/reusable-blocks', name: 'api_editor_reusable_blocks_create', methods: ['POST'])]
	public function create(
		Request $request,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		MfaAuthenticationGate $mfaGate,
		ReusableBlockService $service,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$mfaGate->allowsFullyAuthenticatedUser() || !$this->canEdit($user, $permissionChecker)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode((string) $request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		$scope = (string) ($payload['scope'] ?? 'site');
		$targetSiteId = 'global' === $scope ? 0 : $this->currentSiteId();
		if (0 === $targetSiteId && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can create global reusable blocks.'], Response::HTTP_FORBIDDEN);
		}

		$title = (string) ($payload['title'] ?? '');
		$kind = (string) ($payload['kind'] ?? ReusableBlock::KIND_SYNCED);
		$category = is_string($payload['category'] ?? null) ? $payload['category'] : null;
		$description = is_string($payload['description'] ?? null) ? $payload['description'] : null;
		$node = $payload['node'] ?? $payload['nodes'] ?? null;
		if (!is_array($node)) {
			return $this->json(['error' => 'Block node payload is required.'], Response::HTTP_BAD_REQUEST);
		}

		$canPublish = (new ContentAccessPolicy($permissionChecker, $siteAccessPolicy))->canAccessContext($user, 'reusable_block', 'publish');
		$publish = $canPublish && (bool) ($payload['publish'] ?? true);

		try {
			$created = $service->createFromSubtree($title, $kind, $node, $targetSiteId, $user, $category, $description, $publish);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		return $this->json([
			'id' => (int) $created->getId(),
			'title' => $created->getTitle(),
			'kind' => $created->getKind(),
			'category' => $created->getCategory() ?? 'general',
			'rootType' => $created->getRootType(),
			'siteId' => (int) $created->getSiteId(),
			'isGlobal' => 0 === (int) $created->getSiteId(),
			'isPublished' => (bool) $created->isPublished(),
		], Response::HTTP_CREATED);
	}

	#[Route('/api/editor/reusable-blocks/{id}/expand', name: 'api_editor_reusable_blocks_expand', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function expand(
		int $id,
		PermissionChecker $permissionChecker,
		ReusableBlockRepository $repository,
		ReusableBlockService $service,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->canRead($user, $permissionChecker)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$block = $repository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$block instanceof ReusableBlock) {
			return $this->json(['error' => 'Reusable block not found'], Response::HTTP_NOT_FOUND);
		}

		$siteId = $this->currentSiteId();
		$blockSiteId = (int) $block->getSiteId();
		if (0 !== $blockSiteId && $blockSiteId !== $siteId) {
			return $this->json(['error' => 'Reusable block not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->json([
			'id' => (int) $block->getId(),
			'title' => $block->getTitle(),
			'kind' => $block->getKind(),
			'nodes' => $service->expandForDetach($block, true),
		]);
	}

	private function canRead(User $user, PermissionChecker $permissionChecker): bool
	{
		$policy = new ContentAccessPolicy($permissionChecker);

		return $policy->canAccessContext($user, 'reusable_block', 'read')
			|| $policy->canAccessContext($user, 'template', 'write')
			|| $policy->canAccessContext($user, 'page', 'write');
	}

	private function canEdit(User $user, PermissionChecker $permissionChecker): bool
	{
		$policy = new ContentAccessPolicy($permissionChecker);

		return $policy->canAccessContext($user, 'reusable_block', 'write')
			|| $policy->canAccessContext($user, 'template', 'write');
	}

	private function currentSiteId(): int
	{
		return SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
	}
}
