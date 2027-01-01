<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Site\SiteLifecycleService;
use iikiti\CMS\Site\SiteStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * End-to-end Admin & MCP API for Site lifecycle management: creation (with
 * domain/basePath, custom settings, DB settings, go-live), updates, database
 * connectivity tests, provisioning, status toggles (`live` / `disabled` /
 * `maintenance`), and deletion.
 */
#[Route('/api/admin/sites', name: 'api_admin_sites_')]
final class SiteAdminController extends AbstractController
{
	public function __construct(
		private readonly SiteRepository $siteRepository,
		private readonly SiteLifecycleService $lifecycle,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly SudoModeGuard $sudoModeGuard,
	) {
	}

	#[Route('', name: 'list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$user = $this->requireUser();
		$isGlobal = $this->siteAccessPolicy->isGlobalAdmin($user);
		$items = [];

		foreach ($this->siteRepository->findAllWithProperties() as $site) {
			if (!$isGlobal && !$this->siteAccessPolicy->canManageSite($user, $site)) {
				continue;
			}
			$items[] = $this->lifecycle->serializeSite($site, $this->lifecycle->findDatabaseConfig((int) $site->getId()));
		}

		return $this->json(['items' => $items, 'total' => count($items)]);
	}

	#[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function show(int $id): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->findSiteOrFail($id);
		if (!$this->siteAccessPolicy->isGlobalAdmin($user) && !$this->siteAccessPolicy->canManageSite($user, $site)) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		return $this->json($this->lifecycle->serializeSite($site, $this->lifecycle->findDatabaseConfig($id)));
	}

	#[Route('', name: 'create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$user = $this->requireUser();
		if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}
		$this->sudoModeGuard->requireRecentAuthentication('sites:write');

		try {
			$result = $this->lifecycle->create($request->toArray(), $user);

			return $this->json($result, Response::HTTP_CREATED);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}
	}

	#[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->findSiteOrFail($id);
		if (!$this->siteAccessPolicy->isGlobalAdmin($user) && !$this->siteAccessPolicy->canManageSite($user, $site)) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		try {
			return $this->json($this->lifecycle->update($site, $request->toArray(), $user));
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}
	}

	#[Route('/{id}/database/test', name: 'test_database', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function testDatabase(int $id): JsonResponse
	{
		$user = $this->requireUser();
		if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}
		$site = $this->findSiteOrFail($id);

		try {
			$result = $this->lifecycle->testDatabase($site);

			return $this->json($result, $result['ok'] ? Response::HTTP_OK : Response::HTTP_BAD_GATEWAY);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
	}

	#[Route('/{id}/provision', name: 'provision', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function provision(int $id): JsonResponse
	{
		$user = $this->requireUser();
		if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}
		$site = $this->findSiteOrFail($id);

		try {
			return $this->json($this->lifecycle->provision($site));
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
	}

	#[Route('/{id}/status', name: 'set_status', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function setStatus(int $id, Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->findSiteOrFail($id);
		if (!$this->siteAccessPolicy->isGlobalAdmin($user) && !$this->siteAccessPolicy->canManageSite($user, $site)) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$data = $request->toArray();
		$rawStatus = is_string($data['status'] ?? null) ? strtolower(trim($data['status'])) : '';
		$status = SiteStatus::tryFrom($rawStatus);
		if (null === $status || in_array($status, [SiteStatus::Provisioning, SiteStatus::Deleting], true)) {
			return $this->json(['error' => 'Status must be one of: live, disabled, maintenance.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$maintenance = is_array($data['maintenance'] ?? null) ? $data['maintenance'] : null;

		return $this->json($this->lifecycle->setStatus($site, $status, $user, $maintenance));
	}

	#[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function delete(int $id, Request $request): JsonResponse
	{
		$user = $this->requireUser();
		if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}
		$this->sudoModeGuard->requireRecentAuthentication('sites:delete');

		$site = $this->findSiteOrFail($id);
		$dropSiteTables = $request->query->getBoolean('dropSiteTables', false);
		$forceLastSite = $request->query->getBoolean('forceLastSite', false);

		try {
			$this->lifecycle->delete($site, $user, $dropSiteTables, $forceLastSite);

			return $this->json(['deleted' => true, 'id' => $id]);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}
	}

	private function requireUser(): User
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			throw $this->createAccessDeniedException('Authentication required.');
		}

		return $user;
	}

	private function findSiteOrFail(int $id): Site
	{
		$site = $this->siteRepository->find($id);
		if (!$site instanceof Site) {
			throw $this->createNotFoundException(sprintf('Site #%d not found.', $id));
		}

		return $site;
	}
}
