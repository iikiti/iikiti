<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use iikiti\CMS\Content\Reference\ImpactGuardService;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\Page\PagePathManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin API for hierarchical Pages / Content Tree management, cloning,
 * reparenting, localized variants, and conflict-checked deletion.
 */
#[AsController]
#[IsGranted('ROLE_EDITOR')]
class PageAdminController extends AppController
{
	#[Route('/api/admin/pages/tree', name: 'api_admin_pages_tree', methods: ['GET'])]
	public function tree(
		Request $request,
		PageRepository $pages,
		PermissionChecker $permissionChecker,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !new ContentAccessPolicy($permissionChecker)->canAccessContext($user, 'page', 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		$search = strtolower(trim($request->query->get('q', '')));

		$all = $pages->findBySiteWithProperties($siteId);

		$nodes = [];
		foreach ($all as $page) {
			$id = (int) ($page->getId() ?? 0);
			$title = $page->getTitle();
			$slug = $page->getSlug() ?? '';
			$path = $page->getPagePath() ?? $slug;
			if ('' !== $search && !str_contains(strtolower($title), $search) && !str_contains(strtolower($path), $search)) {
				continue;
			}
			$nodes[] = $this->serializePage($page);
		}

		return $this->json([
			'items' => $nodes,
			'supportedLocales' => array_map(
				static fn (\iikiti\CMS\Value\LocaleTag $t): string => (string) $t,
				$site?->getSupportedContentLocales() ?? [],
			),
		]);
	}

	#[Route('/api/admin/pages/{id}', name: 'api_admin_pages_show', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function show(
		int $id,
		PageRepository $pages,
		PermissionChecker $permissionChecker,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !new ContentAccessPolicy($permissionChecker)->canAccessContext($user, 'page', 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$page = $pages->find($id);
		if (!$page instanceof Page) {
			return $this->json(['error' => sprintf('Page #%d not found.', $id)], Response::HTTP_NOT_FOUND);
		}
		if (SiteRegistry::hasCurrent() && (int) $page->getSiteId() !== (int) (SiteRegistry::getCurrent()->getId() ?? 0)) {
			return $this->json(['error' => sprintf('Page #%d not found.', $id)], Response::HTTP_NOT_FOUND);
		}

		return $this->json($this->serializePage($page));
	}

	#[Route('/api/admin/pages', name: 'api_admin_pages_create', methods: ['POST'])]
	public function create(
		Request $request,
		PermissionChecker $permissionChecker,
		PageRepository $pages,
		PagePathManager $pathManager,
		EntityManagerInterface $entityManager,
		?AuditRecorder $auditRecorder = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !new ContentAccessPolicy($permissionChecker)->canAccessContext($user, 'page', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		$title = trim((string) ($payload['title'] ?? ''));
		$slug = trim((string) ($payload['slug'] ?? ''));
		if ('' === $title || mb_strlen($title) > 255) {
			return $this->json(['error' => 'Title must be between 1 and 255 characters.'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$parentId = isset($payload['parentId']) && is_numeric($payload['parentId']) ? (int) $payload['parentId'] : null;
		$position = is_numeric($payload['position'] ?? null) ? (int) $payload['position'] : 0;

		$page = new Page();
		$page->setProperties(new ArrayCollection());
		$page->setSiteId($siteId);
		$page->setCreatorId((int) ($user->getId() ?? 0));
		$page->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$page->setProperty('title', $title);
		$page->setProperty('slug', '' !== $slug ? $slug : $this->slugify($title));
		$page->setParentId($parentId);
		$page->setPosition($position);
		if (isset($payload['templateId']) && is_numeric($payload['templateId'])) {
			$templateId = (int) $payload['templateId'];
			$template = $entityManager->find(\iikiti\CMS\Entity\Object\Template::class, $templateId);
			if (!$template instanceof \iikiti\CMS\Entity\Object\Template) {
				return $this->json(['error' => sprintf('Template #%d not found.', $templateId)], Response::HTTP_BAD_REQUEST);
			}
			$templateSiteId = (int) $template->getSiteId();
			if (0 !== $templateSiteId && $templateSiteId !== $siteId) {
				return $this->json(['error' => sprintf('Template #%d does not belong to this site.', $templateId)], Response::HTTP_BAD_REQUEST);
			}
			$page->setProperty('template_id', $templateId);
		}

		try {
			$entityManager->getConnection()->transactional(static function () use ($entityManager, $pathManager, $page): void {
				$entityManager->persist($page);
				$entityManager->flush();
				$pathManager->syncPageAndDescendants($page);
			});
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		$auditRecorder?->record(
			summary: sprintf('Created page #%d (%s)', (int) $page->getId(), $title),
			action: 'created',
			objectType: 'Page',
			objectId: (int) $page->getId(),
		);

		return $this->json($this->serializePage($page), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/pages/{id}', name: 'api_admin_pages_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
	public function update(
		int $id,
		Request $request,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		PageRepository $pages,
		PagePathManager $pathManager,
		EntityManagerInterface $entityManager,
		?ImpactGuardService $impactGuard = null,
	): JsonResponse {
		$user = $this->getUser();
		$page = $this->loadPage($pages, $id);
		if (!$page instanceof Page) {
			return $this->json(['error' => 'Page not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !new ContentAccessPolicy($permissionChecker, $siteAccessPolicy)->canAccessTarget($user, 'page', 'write', $page)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		if (is_string($payload['title'] ?? null) && '' !== trim($payload['title'])) {
			$page->setProperty('title', trim($payload['title']));
		}
		$resyncPath = false;
		if (is_string($payload['slug'] ?? null) && '' !== trim($payload['slug'])) {
			$page->setProperty('slug', trim($payload['slug']));
			$resyncPath = true;
		}
		if (array_key_exists('templateId', $payload)) {
			if (is_numeric($payload['templateId'])) {
				$templateId = (int) $payload['templateId'];
				$template = $entityManager->find(\iikiti\CMS\Entity\Object\Template::class, $templateId);
				if (!$template instanceof \iikiti\CMS\Entity\Object\Template) {
					return $this->json(['error' => sprintf('Template #%d not found.', $templateId)], Response::HTTP_BAD_REQUEST);
				}
				$pageSiteId = (int) $page->getSiteId();
				$templateSiteId = (int) $template->getSiteId();
				if (0 !== $templateSiteId && $templateSiteId !== $pageSiteId) {
					return $this->json(['error' => sprintf('Template #%d does not belong to this site.', $templateId)], Response::HTTP_BAD_REQUEST);
				}
				$page->setProperty('template_id', $templateId);
			} else {
				$page->setProperty('template_id', null);
			}
		}

		try {
			$entityManager->getConnection()->transactional(static function () use ($entityManager, $pathManager, $page, $resyncPath): void {
				$entityManager->flush();
				if ($resyncPath) {
					$pathManager->syncPageAndDescendants($page);
				}
			});
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json($this->serializePage($page));
	}

	#[Route('/api/admin/pages/{id}/move', name: 'api_admin_pages_move', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function move(
		int $id,
		Request $request,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		PageRepository $pages,
		PagePathManager $pathManager,
	): JsonResponse {
		$user = $this->getUser();
		$page = $this->loadPage($pages, $id);
		if (!$page instanceof Page) {
			return $this->json(['error' => 'Page not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !new ContentAccessPolicy($permissionChecker, $siteAccessPolicy)->canAccessTarget($user, 'page', 'write', $page)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		if (array_key_exists('parentId', $payload)) {
			$page->setParentId(is_numeric($payload['parentId']) ? (int) $payload['parentId'] : null);
		}
		if (is_numeric($payload['position'] ?? null)) {
			$page->setPosition((int) $payload['position']);
		}

		try {
			$pathManager->syncPageAndDescendants($page);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json($this->serializePage($page));
	}

	#[Route('/api/admin/pages/{id}/clone', name: 'api_admin_pages_clone', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function clonePage(
		int $id,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		PageRepository $pages,
		PagePathManager $pathManager,
		EntityManagerInterface $entityManager,
	): JsonResponse {
		$user = $this->getUser();
		$source = $this->loadPage($pages, $id);
		if (!$source instanceof Page) {
			return $this->json(['error' => 'Page not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !new ContentAccessPolicy($permissionChecker, $siteAccessPolicy)->canAccessTarget($user, 'page', 'write', $source)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$copy = new Page();
		$copy->setProperties(new ArrayCollection());
		$copy->setSiteId((int) $source->getSiteId());
		$copy->setCreatorId((int) ($user->getId() ?? 0));
		$copy->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$copy->setParentId($source->getParentId());
		$copy->setPosition($source->getPosition() + 1);
		$copy->setProperty('title', $source->getTitle().' (Copy)');
		$baseSlug = substr($source->getSlug() ?? 'page', 0, 118);
		$copy->setProperty('slug', $baseSlug.'-copy-'.substr(bin2hex(random_bytes(3)), 0, 4));
		foreach (['dynamic_blocks', 'dynamic_blocks_draft', 'dynamic_blocks_locales', 'dynamic_blocks_draft_locales', 'settings', 'template_id'] as $propName) {
			$val = $source->getProperties()->get($propName)?->getValue();
			if (null !== $val) {
				$copy->setProperty($propName, $val);
			}
		}

		try {
			$entityManager->getConnection()->transactional(static function () use ($entityManager, $pathManager, $copy): void {
				$entityManager->persist($copy);
				$entityManager->flush();
				$pathManager->syncPageAndDescendants($copy);
			});
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json($this->serializePage($copy), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/pages/{id}/variants', name: 'api_admin_pages_variants_create', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function createVariant(
		int $id,
		Request $request,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		PageRepository $pages,
		EntityManagerInterface $entityManager,
	): JsonResponse {
		$user = $this->getUser();
		$page = $this->loadPage($pages, $id);
		if (!$page instanceof Page) {
			return $this->json(['error' => 'Page not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !new ContentAccessPolicy($permissionChecker, $siteAccessPolicy)->canAccessTarget($user, 'page', 'write', $page)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		$rawLocale = is_string($payload['locale'] ?? null) ? trim($payload['locale']) : '';
		try {
			$parsedLocale = '' !== $rawLocale ? \iikiti\CMS\Value\LocaleTag::tryFromString($rawLocale) : null;
		} catch (\InvalidArgumentException) {
			$parsedLocale = null;
		}
		if (null === $parsedLocale) {
			return $this->json(['error' => 'Valid BCP 47 locale is required.'], Response::HTTP_BAD_REQUEST);
		}
		$locale = $parsedLocale->getTag();

		$draftLocales = $page->getProperties()->get('dynamic_blocks_draft_locales')?->getValue();
		$draftLocales = is_array($draftLocales) ? $draftLocales : [];
		if (!isset($draftLocales[$locale])) {
			$base = $page->getProperties()->get('dynamic_blocks_draft')?->getValue() ??
				$page->getProperties()->get('dynamic_blocks')?->getValue() ??
				[];
			$draftLocales[$locale] = is_array($base) ? $base : [];
			$page->setProperty('dynamic_blocks_draft_locales', $draftLocales);
			$entityManager->flush();
		}

		return $this->json($this->serializePage($page), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/pages/{id}/publish', name: 'api_admin_pages_publish', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function publishPage(
		int $id,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		PageRepository $pages,
		ContentPublishingManager $publishingManager,
	): JsonResponse {
		$user = $this->getUser();
		$page = $this->loadPage($pages, $id);
		if (!$page instanceof Page) {
			return $this->json(['error' => 'Page not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !new ContentAccessPolicy($permissionChecker, $siteAccessPolicy)->canAccessTarget($user, 'page', 'publish', $page)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$outcome = $publishingManager->requestPublish('object', $id, $user);

		return $this->json($outcome, $outcome['ok'] ? Response::HTTP_OK : Response::HTTP_CONFLICT);
	}

	#[Route('/api/admin/pages/{id}', name: 'api_admin_pages_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function deletePage(
		int $id,
		Request $request,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		PageRepository $pages,
		PagePathManager $pathManager,
		EntityManagerInterface $entityManager,
		?ImpactGuardService $impactGuard = null,
	): JsonResponse {
		$user = $this->getUser();
		$page = $this->loadPage($pages, $id);
		if (!$page instanceof Page) {
			return $this->json(['error' => 'Page not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !new ContentAccessPolicy($permissionChecker, $siteAccessPolicy)->canAccessTarget($user, 'page', 'delete', $page)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		/** @var list<Page> $children */
		$children = $pages->createQueryBuilder('p', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('p.properties', 'props')->
			addSelect('props')->
			where('p.parentId = :pid')->
			andWhere('p.site = :siteId')->
			setParameter('pid', $id)->
			setParameter('siteId', (int) $page->getSiteId())->
			orderBy('p.position', \SortDirection::Ascending)->
			addOrderBy('p.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		$force = $request->query->getBoolean('force');
		if ([] !== $children && !$force) {
			return $this->json([
				'error' => sprintf('Page has %d child page(s). Pass ?force=1 to reparent them to the parent and delete.', count($children)),
				'childrenCount' => count($children),
			], Response::HTTP_CONFLICT);
		}

		if (null !== $impactGuard) {
			try {
				$impactGuard->assertCanProceed('page', (string) $id, 'delete', (int) $page->getSiteId(), $force, $user);
			} catch (EntityImpactConflictException $e) {
				return $this->json($e->toResponsePayload(), Response::HTTP_CONFLICT);
			}
		}

		$newParentId = $page->getParentId();
		try {
			$entityManager->getConnection()->transactional(static function () use ($entityManager, $pathManager, $page, $children, $newParentId): void {
				$entityManager->remove($page);
				$entityManager->flush();

				foreach ($children as $child) {
					$child->setParentId($newParentId);
					$pathManager->syncPageAndDescendants($child);
				}
			});
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json(['ok' => true, 'deleted' => $id]);
	}

	private function loadPage(PageRepository $pages, int $id): ?Page
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$page = $pages->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$page instanceof Page || (int) $page->getSiteId() !== $siteId) {
			return null;
		}

		return $page;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializePage(Page $page): array
	{
		$path = $page->getPagePath() ?? $page->getSlug() ?? '';

		return [
			'id' => (int) $page->getId(),
			'title' => $page->getTitle(),
			'slug' => $page->getSlug(),
			'path' => $path,
			'parentId' => $page->getParentId(),
			'position' => $page->getPosition(),
			'isPublished' => (bool) $page->isPublished(),
			'publishState' => $page->getPublishState(),
			'locales' => $page->getLocalizedVariants(),
			'editorUrl' => '' !== $path ? '/'.ltrim($path, '/').'?edit' : null,
		];
	}

	private function slugify(string $title): string
	{
		$slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', trim($title)));
		$slug = trim($slug, '-');

		return '' !== $slug ? substr($slug, 0, 120) : 'page-'.substr(bin2hex(random_bytes(3)), 0, 6);
	}
}
