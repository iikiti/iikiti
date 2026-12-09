<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api;

use iikiti\CMS\Content\Release\Adapter\ReleaseItemDraftInput;
use iikiti\CMS\Content\Release\ContentReleaseManager;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewLinkManager;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * REST API (automatically exposed to MCP) for Coordinated Content Releases / Campaigns.
 */
#[AsController]
#[Route('/api/content/releases')]
final readonly class ContentReleaseController
{
	public function __construct(
		private ContentReleaseManager $manager,
		private ReleasePreviewLinkManager $previewLinks,
		private Security $security,
	) {
	}

	#[Route('', name: 'api_content_releases_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		[$site, $user] = $this->requireContext();
		$status = $request->query->get('status');
		$limit = (int) $request->query->get('limit', 50);
		$offset = (int) $request->query->get('offset', 0);

		$items = $this->manager->listReleases($site, $user, is_string($status) ? $status : null, $limit, $offset);
		$total = $this->manager->countReleases($site, $user, is_string($status) ? $status : null);

		return new JsonResponse(['items' => $items, 'total' => $total]);
	}

	#[Route('', name: 'api_content_releases_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		[$site, $user] = $this->requireContext();
		$data = $this->decodeJson($request);
		/** @var list<string> $tags */
		$tags = is_array($data['tags'] ?? null) ? array_values(array_filter($data['tags'], 'is_string')) : [];

		$release = $this->manager->createRelease(
			$site,
			$user,
			is_string($data['name'] ?? null) ? $data['name'] : '',
			is_string($data['description'] ?? null) ? $data['description'] : '',
			is_string($data['scheduledAt'] ?? null) ? $data['scheduledAt'] : null,
			$tags,
		);

		return new JsonResponse($release, Response::HTTP_CREATED);
	}

	#[Route('/by-target/{type<[a-z0-9_]+>}/{id<\d+>}', name: 'api_content_releases_by_target', methods: ['GET'])]
	public function byTarget(string $type, int $id): JsonResponse
	{
		[$site, $user] = $this->requireContext();

		return new JsonResponse($this->manager->getTargetReleaseSummary($type, $id, $site, $user));
	}

	#[Route('/{id<\d+>}', name: 'api_content_releases_get', methods: ['GET'])]
	public function get(int $id): JsonResponse
	{
		[$site, $user] = $this->requireContext();

		return new JsonResponse($this->manager->getRelease($id, $site, $user));
	}

	#[Route('/{id<\d+>}', name: 'api_content_releases_update', methods: ['PATCH'])]
	public function update(int $id, Request $request): JsonResponse
	{
		[$site, $user] = $this->requireContext();

		return new JsonResponse($this->manager->updateRelease($id, $site, $user, $this->decodeJson($request)));
	}

	#[Route('/{id<\d+>}', name: 'api_content_releases_delete', methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		[$site, $user] = $this->requireContext();
		$this->manager->deleteRelease($id, $site, $user);

		return new JsonResponse(null, Response::HTTP_NO_CONTENT);
	}

	#[Route('/{id<\d+>}/items', name: 'api_content_releases_add_item', methods: ['POST'])]
	public function addItem(int $id, Request $request): JsonResponse
	{
		[$site, $user] = $this->requireContext();
		$data = $this->decodeJson($request);
		$targetType = is_string($data['targetType'] ?? null) ? $data['targetType'] : '';
		$operation = is_string($data['operation'] ?? null) ? $data['operation'] : 'publish';
		$targetId = is_numeric($data['targetId'] ?? null) ? (int) $data['targetId'] : null;
		$pinnedRev = is_numeric($data['pinnedRevisionNumber'] ?? null) ? (int) $data['pinnedRevisionNumber'] : null;
		$sortOrder = is_numeric($data['sortOrder'] ?? null) ? (int) $data['sortOrder'] : 100;
		$stagedPayload = is_array($data['stagedPayload'] ?? null) ? $data['stagedPayload'] : null;
		$adapterKey = is_string($data['adapterKey'] ?? null) ? $data['adapterKey'] : null;

		$item = $this->manager->addItem(
			$id,
			$site,
			$user,
			new ReleaseItemDraftInput($targetType, $targetId, $operation, $stagedPayload, $pinnedRev, $sortOrder),
			$adapterKey,
		);

		return new JsonResponse($item, Response::HTTP_CREATED);
	}

	#[Route('/{id<\d+>}/items/{itemId<\d+>}', name: 'api_content_releases_update_item', methods: ['PATCH'])]
	public function updateItem(int $id, int $itemId, Request $request): JsonResponse
	{
		[$site, $user] = $this->requireContext();

		return new JsonResponse($this->manager->updateItem($id, $itemId, $site, $user, $this->decodeJson($request)));
	}

	#[Route('/{id<\d+>}/items/{itemId<\d+>}', name: 'api_content_releases_remove_item', methods: ['DELETE'])]
	public function removeItem(int $id, int $itemId): JsonResponse
	{
		[$site, $user] = $this->requireContext();
		$this->manager->removeItem($id, $itemId, $site, $user);

		return new JsonResponse(null, Response::HTTP_NO_CONTENT);
	}

	#[Route('/{id<\d+>}/diff', name: 'api_content_releases_diff', methods: ['GET'])]
	public function diff(int $id): JsonResponse
	{
		[$site, $user] = $this->requireContext();

		return new JsonResponse(['items' => $this->manager->getDiff($id, $site, $user)]);
	}

	#[Route('/{id<\d+>}/conflicts', name: 'api_content_releases_conflicts', methods: ['GET'])]
	public function conflicts(int $id): JsonResponse
	{
		[$site, $user] = $this->requireContext();
		$conflicts = $this->manager->getConflicts($id, $site, $user);

		return new JsonResponse(['conflicts' => $conflicts, 'hasBlocking' => [] !== array_filter($conflicts, static fn (array $c): bool => true === ($c['blocking'] ?? false))]);
	}

	#[Route('/{id<\d+>}/transitions/{transition}', name: 'api_content_releases_transition', methods: ['POST'])]
	public function transition(int $id, string $transition, Request $request): JsonResponse
	{
		[$site, $user] = $this->requireContext();

		return new JsonResponse($this->manager->applyTransition($id, $site, $user, $transition, $this->decodeJson($request)));
	}

	#[Route('/{id<\d+>}/rollback', name: 'api_content_releases_rollback', methods: ['POST'])]
	public function rollback(int $id, Request $request): JsonResponse
	{
		[$site, $user] = $this->requireContext();
		$data = $this->decodeJson($request);

		return new JsonResponse($this->manager->rollbackRelease(
			$id,
			$site,
			$user,
			true === ($data['force'] ?? false),
			is_string($data['reason'] ?? null) ? $data['reason'] : '',
		));
	}

	#[Route('/{id<\d+>}/previews', name: 'api_content_releases_previews_list', methods: ['GET'])]
	public function listPreviews(int $id): JsonResponse
	{
		[$site, $user] = $this->requireContext();
		$this->manager->getRelease($id, $site, $user);

		return new JsonResponse(['items' => $this->previewLinks->listLinks($id, $site, $user)]);
	}

	#[Route('/{id<\d+>}/previews', name: 'api_content_releases_previews_create', methods: ['POST'])]
	public function createPreview(int $id, Request $request): JsonResponse
	{
		[$site, $user] = $this->requireContext();
		$this->manager->getRelease($id, $site, $user);
		$data = $this->decodeJson($request);

		$link = $this->previewLinks->createLink(
			$id,
			$site,
			$user,
			is_string($data['label'] ?? null) ? $data['label'] : '',
			is_numeric($data['ttl'] ?? null) ? (int) $data['ttl'] : 86400,
			is_numeric($data['maxViews'] ?? null) ? (int) $data['maxViews'] : null,
			is_string($data['entryPath'] ?? null) ? $data['entryPath'] : '/',
		);

		return new JsonResponse($link, Response::HTTP_CREATED);
	}

	#[Route('/previews/{tokenId}', name: 'api_content_releases_previews_revoke', requirements: ['tokenId' => '[a-f0-9]{32}'], methods: ['DELETE'])]
	public function revokePreview(string $tokenId): JsonResponse
	{
		[$site, $user] = $this->requireContext();
		$this->previewLinks->revokeLink($tokenId, $site, $user);

		return new JsonResponse(null, Response::HTTP_NO_CONTENT);
	}

	/** @return array{0: Site, 1: User} */
	private function requireContext(): array
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authentication required.');
		}
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || null === $site->getId()) {
			throw new BadRequestHttpException('A site context is required.');
		}

		return [$site, $user];
	}

	/** @return array<string, mixed> */
	private function decodeJson(Request $request): array
	{
		$raw = trim($request->getContent());
		if ('' === $raw) {
			return [];
		}
		try {
			$decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new BadRequestHttpException('Invalid JSON request body.');
		}
		if (!is_array($decoded)) {
			throw new BadRequestHttpException('JSON body must be an object.');
		}

		return $decoded;
	}
}
