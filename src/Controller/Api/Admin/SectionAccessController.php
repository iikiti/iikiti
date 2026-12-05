<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Entity\Object\DigitalAssetFolder;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\DigitalAssetFolderRepository;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SectionAccessManager;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_SITE_MANAGER')]
final readonly class SectionAccessController
{
	public function __construct(
		private PageRepository $pages,
		private DigitalAssetFolderRepository $folders,
		private SiteRepository $sites,
		private SectionAccessManager $sectionAccessManager,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
	) {
	}

	#[Route('/api/admin/pages/{id}/access', name: 'api_admin_page_access_get', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function getPageAccess(int $id): JsonResponse
	{
		[$page, $site] = $this->resolveAuthorizedPage($id);

		return new JsonResponse($this->sectionAccessManager->getPolicyForObject($page, $site));
	}

	#[Route('/api/admin/pages/{id}/access', name: 'api_admin_page_access_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function updatePageAccess(int $id, Request $request): JsonResponse
	{
		[$page, $site] = $this->resolveAuthorizedPage($id);
		[$mode, $groupIds] = $this->parseAccessPayload($request);

		try {
			$this->sectionAccessManager->setRule($page, $mode, $groupIds);
		} catch (\InvalidArgumentException $e) {
			throw new UnprocessableEntityHttpException($e->getMessage(), $e);
		}

		return new JsonResponse($this->sectionAccessManager->getPolicyForObject($page, $site));
	}

	#[Route('/api/admin/dam/folders/{id}/access', name: 'api_admin_dam_folder_access_get', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function getFolderAccess(int $id): JsonResponse
	{
		$folder = $this->resolveAuthorizedFolder($id);
		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;

		return new JsonResponse($this->sectionAccessManager->getPolicyForObject($folder, $currentSite));
	}

	#[Route('/api/admin/dam/folders/{id}/access', name: 'api_admin_dam_folder_access_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function updateFolderAccess(int $id, Request $request): JsonResponse
	{
		$folder = $this->resolveAuthorizedFolder($id);
		[$mode, $groupIds] = $this->parseAccessPayload($request);

		try {
			$this->sectionAccessManager->setRule($folder, $mode, $groupIds);
		} catch (\InvalidArgumentException $e) {
			throw new UnprocessableEntityHttpException($e->getMessage(), $e);
		}

		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;

		return new JsonResponse($this->sectionAccessManager->getPolicyForObject($folder, $currentSite));
	}

	/**
	 * @return array{0: Page, 1: ?Site}
	 */
	private function resolveAuthorizedPage(int $id): array
	{
		$page = $this->pages->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$page instanceof Page) {
			throw new NotFoundHttpException('Page not found.');
		}

		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authentication required.');
		}

		$siteId = (int) $page->getSiteId();
		$site = $siteId > 0 ? $this->sites->find($siteId, null, null, ['filterBySite' => false]) : null;
		$resolvedSite = $site instanceof Site ? $site : null;

		if (!$this->siteAccessPolicy->isGlobalAdmin($user) && (null === $resolvedSite || !$this->siteAccessPolicy->canManageSite($user, $resolvedSite, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))) {
			throw new AccessDeniedHttpException('You do not have permission to manage access for this page.');
		}

		return [$page, $resolvedSite];
	}

	private function resolveAuthorizedFolder(int $id): DigitalAssetFolder
	{
		$folder = $this->folders->find($id);
		if (!$folder instanceof DigitalAssetFolder) {
			throw new NotFoundHttpException('Folder not found.');
		}

		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authentication required.');
		}

		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $folder;
		}

		$accessSites = $folder->getAccessSites();
		if (1 === $accessSites->count()) {
			$onlySite = $accessSites->first();
			if ($onlySite instanceof Site && $this->siteAccessPolicy->canManageSite($user, $onlySite, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
				return $folder;
			}
		}

		throw new AccessDeniedHttpException('Only global administrators can manage access rules on shared DAM folders.');
	}

	/**
	 * @return array{0: string, 1: list<int>}
	 */
	private function parseAccessPayload(Request $request): array
	{
		try {
			$payload = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new BadRequestHttpException('Invalid JSON payload.');
		}
		if (!\is_array($payload) || !\is_string($payload['mode'] ?? null)) {
			throw new BadRequestHttpException('Expected JSON object with "mode".');
		}

		$groupIds = [];
		if (\is_array($payload['allowedGroupIds'] ?? null)) {
			foreach ($payload['allowedGroupIds'] as $gid) {
				if (is_numeric($gid) && (int) $gid > 0) {
					$groupIds[] = (int) $gid;
				}
			}
		}

		return [$payload['mode'], array_values(array_unique($groupIds))];
	}
}
