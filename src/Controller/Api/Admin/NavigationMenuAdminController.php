<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use iikiti\CMS\Content\Reference\ImpactGuardService;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\NavigationMenu;
use iikiti\CMS\Entity\Object\NavigationMenuItem;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Repository\Object\NavigationMenuItemRepository;
use iikiti\CMS\Repository\Object\NavigationMenuRepository;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Repository\Object\TaxonomyRepository;
use iikiti\CMS\Repository\Object\TaxonomyTermRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\Navigation\MenuLocation;
use iikiti\CMS\Web\Navigation\MenuLocationRegistry;
use iikiti\CMS\Web\Navigation\NavigationMenuService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_AUTHOR')]
class NavigationMenuAdminController extends AppController
{
	#[Route('/api/admin/menus', name: 'api_admin_menus_list', methods: ['GET'])]
	public function list(
		NavigationMenuRepository $menus,
		NavigationMenuItemRepository $items,
		MenuLocationRegistry $locationRegistry,
		PermissionChecker $permissionChecker,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'NavigationMenu', 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$siteId = $this->currentSiteId();
		$allMenus = $menus->findAvailableForSite($siteId);
		$menuIds = array_values(array_filter(
			array_map(static fn (NavigationMenu $m): int => (int) ($m->getId() ?? 0), $allMenus),
			static fn (int $id): bool => $id > 0,
		));
		$counts = $items->countByMenuIds($menuIds);

		return $this->json([
			'items' => array_map(fn (NavigationMenu $m): array => $this->serializeMenu($m, $counts[(int) $m->getId()] ?? 0), $allMenus),
			'locations' => array_map(static fn (MenuLocation $loc): array => $loc->toArray(), $locationRegistry->all()),
		]);
	}

	#[Route('/api/admin/menus', name: 'api_admin_menus_create', methods: ['POST'])]
	public function create(
		Request $request,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		NavigationMenuService $service,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'NavigationMenu', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		$scope = (string) ($payload['scope'] ?? 'site');
		$siteId = 'global' === $scope ? 0 : $this->currentSiteId();
		if (0 === $siteId && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can create global navigation menus.'], Response::HTTP_FORBIDDEN);
		}

		try {
			$name = is_string($payload['name'] ?? null) || is_array($payload['name'] ?? null) ? $payload['name'] : '';
			$menu = $service->createMenu(
				siteId: $siteId,
				name: $name,
				slug: is_string($payload['slug'] ?? null) ? $payload['slug'] : null,
				location: is_string($payload['location'] ?? null) ? $payload['location'] : null,
				maxDepth: isset($payload['maxDepth']) && is_numeric($payload['maxDepth']) ? (int) $payload['maxDepth'] : null,
				description: is_string($payload['description'] ?? null) ? $payload['description'] : '',
				actor: $user,
			);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json($this->serializeMenu($menu, 0), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/menus/targets', name: 'api_admin_menus_targets', methods: ['GET'])]
	public function searchTargets(
		Request $request,
		PermissionChecker $permissionChecker,
		ContentObjectAccessGuard $accessGuard,
		PageRepository $pages,
		CustomContentEntryRepository $entries,
		TaxonomyRepository $taxonomies,
		TaxonomyTermRepository $terms,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'NavigationMenu', 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$type = strtolower(trim($request->query->getString('type', 'page')));
		$q = strtolower(trim($request->query->getString('q', '')));
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$siteId = $this->currentSiteId();
		$results = [];

		if ('page' === $type) {
			if (!$permissionChecker->canAccess($user, 'Page', 'read')) {
				return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
			}
			/** @var list<Page> $rows */
			$rows = $pages->createQueryBuilder('p', null, ['filterBySite' => false, 'filterByPublished' => false])->
				leftJoin('p.properties', 'props', 'WITH', 'props.name IN (:navProps)')->
				addSelect('props')->
				where('p.site = :siteId')->
				setParameter('siteId', $siteId)->
				setParameter('navProps', ['title', 'slug'])->
				orderBy('p.pagePath', \SortDirection::Ascending)->
				getQuery()->
				getResult();

			foreach ($rows as $page) {
				if (!$accessGuard->canView($user, $page, $site)) {
					continue;
				}
				$title = $page->getTitle();
				$path = '/'.trim($page->getPagePath() ?? $page->getSlug() ?? '', '/');
				if ('' !== $q && !str_contains(strtolower($title), $q) && !str_contains(strtolower($path), $q)) {
					continue;
				}
				$results[] = [
					'id' => (int) $page->getId(),
					'type' => 'page',
					'label' => '' !== $title ? $title : $path,
					'path' => $path,
				];
				if (count($results) >= 50) {
					break;
				}
			}
		} elseif ('customcontententry' === $type) {
			if (!$permissionChecker->canAccess($user, 'CustomContentEntry', 'read')) {
				return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
			}
			/** @var list<CustomContentEntry> $rows */
			$rows = $entries->createQueryBuilder('e', null, ['filterBySite' => false, 'filterByPublished' => false])->
				leftJoin('e.properties', 'props', 'WITH', 'props.name IN (:navProps)')->
				addSelect('props')->
				where('e.site = :siteId')->
				setParameter('siteId', $siteId)->
				setParameter('navProps', ['title', 'slug'])->
				orderBy('e.id', \SortDirection::Descending)->
				getQuery()->
				getResult();

			foreach ($rows as $entry) {
				if (!$accessGuard->canView($user, $entry, $site)) {
					continue;
				}
				$title = $entry->getTitle();
				$path = '/'.trim($entry->getPath() ?? $entry->getSlug() ?? '', '/');
				if ('' !== $q && !str_contains(strtolower($title), $q) && !str_contains(strtolower($path), $q)) {
					continue;
				}
				$results[] = [
					'id' => (int) $entry->getId(),
					'type' => 'customcontententry',
					'label' => '' !== $title ? $title : $path,
					'path' => $path,
				];
				if (count($results) >= 50) {
					break;
				}
			}
		} elseif ('taxonomy' === $type) {
			if (!$permissionChecker->canAccess($user, 'Taxonomy', 'read')) {
				return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
			}
			foreach ($taxonomies->findAvailableForSite($siteId) as $tax) {
				$label = $tax->getLabel();
				$slug = (string) $tax->getSlug();
				if ('' !== $q && !str_contains(strtolower($label), $q) && !str_contains(strtolower($slug), $q)) {
					continue;
				}
				$results[] = [
					'id' => (int) $tax->getId(),
					'type' => 'taxonomy',
					'label' => $label,
					'path' => $slug,
				];
				if (count($results) >= 50) {
					break;
				}
			}
		} elseif ('taxonomyterm' === $type) {
			if (!$permissionChecker->canAccess($user, 'TaxonomyTerm', 'read')) {
				return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
			}
			foreach ($taxonomies->findAvailableForSite($siteId) as $tax) {
				foreach ($terms->findByTaxonomy((int) $tax->getId(), (int) $tax->getSiteId()) as $term) {
					$name = $term->getName();
					$path = $term->getTermPath() ?? $term->getSlug() ?? '';
					if ('' !== $q && !str_contains(strtolower($name), $q) && !str_contains(strtolower($path), $q)) {
						continue;
					}
					$results[] = [
						'id' => (int) $term->getId(),
						'type' => 'taxonomyterm',
						'label' => sprintf('%s (%s)', $name, $tax->getLabel()),
						'path' => '/'.$tax->getSlug().'/'.$path,
					];
					if (count($results) >= 50) {
						break 2;
					}
				}
			}
		} else {
			return $this->json(['error' => 'Unsupported target type.'], Response::HTTP_BAD_REQUEST);
		}

		return $this->json(['items' => $results]);
	}

	#[Route('/api/admin/menus/{id}', name: 'api_admin_menus_get', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function getOne(
		int $id,
		NavigationMenuRepository $menus,
		NavigationMenuItemRepository $items,
		PermissionChecker $permissionChecker,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'NavigationMenu', 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$menu = $this->loadMenu($menus, $id);
		if (!$menu instanceof NavigationMenu) {
			return $this->json(['error' => 'Navigation menu not found'], Response::HTTP_NOT_FOUND);
		}

		$menuItems = $items->findByMenu($id, (int) $menu->getSiteId());

		return $this->json([
			'menu' => $this->serializeMenu($menu, count($menuItems)),
			'items' => array_map(fn (NavigationMenuItem $item): array => $this->serializeItem($item), $menuItems),
		]);
	}

	#[Route('/api/admin/menus/{id}', name: 'api_admin_menus_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function update(
		int $id,
		Request $request,
		NavigationMenuRepository $menus,
		NavigationMenuItemRepository $items,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		NavigationMenuService $service,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'NavigationMenu', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$menu = $this->loadMenu($menus, $id);
		if (!$menu instanceof NavigationMenu) {
			return $this->json(['error' => 'Navigation menu not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$permissionChecker->canAccess($user, 'NavigationMenu', 'write', $menu)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $menu->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can modify global navigation menus.'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$updated = $service->updateMenu($menu, $payload);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		$counts = $items->countByMenuIds([$id]);

		return $this->json($this->serializeMenu($updated, $counts[$id] ?? 0));
	}

	#[Route('/api/admin/menus/{id}', name: 'api_admin_menus_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function delete(
		int $id,
		Request $request,
		NavigationMenuRepository $menus,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		NavigationMenuService $service,
		?ImpactGuardService $impactGuard = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'NavigationMenu', 'delete')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$menu = $this->loadMenu($menus, $id);
		if (!$menu instanceof NavigationMenu) {
			return $this->json(['error' => 'Navigation menu not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$permissionChecker->canAccess($user, 'NavigationMenu', 'delete', $menu)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $menu->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can delete global navigation menus.'], Response::HTTP_FORBIDDEN);
		}

		if (null !== $impactGuard) {
			$force = $request->query->getBoolean('force');
			try {
				$impactGuard->assertCanProceed(
					'navigation_menu',
					(string) $id,
					'delete',
					(int) $menu->getSiteId(),
					$force,
					$user,
					crossSiteAdmin: 0 === (int) $menu->getSiteId() && $siteAccessPolicy->isGlobalAdmin($user),
				);
			} catch (EntityImpactConflictException $e) {
				return $this->json($e->toResponsePayload(), Response::HTTP_CONFLICT);
			}
		}

		$service->deleteMenu($menu);

		return $this->json(['ok' => true, 'deleted' => $id]);
	}

	#[Route('/api/admin/menus/{id}/items', name: 'api_admin_menu_items_create', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function createItem(
		int $id,
		Request $request,
		NavigationMenuRepository $menus,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		NavigationMenuService $service,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'NavigationMenuItem', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$menu = $this->loadMenu($menus, $id);
		if (!$menu instanceof NavigationMenu) {
			return $this->json(['error' => 'Navigation menu not found'], Response::HTTP_NOT_FOUND);
		}
		if (0 === (int) $menu->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can modify global navigation menus.'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$item = $service->createItem($menu, $payload, $user);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json($this->serializeItem($item), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/menus/{id}/items/reorder', name: 'api_admin_menu_items_reorder', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function reorderItems(
		int $id,
		Request $request,
		NavigationMenuRepository $menus,
		NavigationMenuItemRepository $items,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		NavigationMenuService $service,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'NavigationMenuItem', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$menu = $this->loadMenu($menus, $id);
		if (!$menu instanceof NavigationMenu) {
			return $this->json(['error' => 'Navigation menu not found'], Response::HTTP_NOT_FOUND);
		}
		if (0 === (int) $menu->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can modify global navigation menus.'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload) || !is_array($payload['items'] ?? null)) {
			return $this->json(['error' => 'Invalid JSON payload; expected items array.'], Response::HTTP_BAD_REQUEST);
		}

		$placements = [];
		foreach ($payload['items'] as $row) {
			if (!is_array($row) || !is_numeric($row['id'] ?? null)) {
				return $this->json(['error' => 'Each reorder entry must include numeric id.'], Response::HTTP_BAD_REQUEST);
			}
			$placements[] = [
				'id' => (int) $row['id'],
				'parentId' => isset($row['parentId']) && is_numeric($row['parentId']) && (int) $row['parentId'] > 0 ? (int) $row['parentId'] : null,
				'position' => isset($row['position']) && is_numeric($row['position']) ? (int) $row['position'] : 0,
			];
		}

		try {
			$service->reorderItems($menu, $placements);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		return $this->json([
			'ok' => true,
			'items' => array_map(fn (NavigationMenuItem $item): array => $this->serializeItem($item), $items->findByMenu($id, (int) $menu->getSiteId())),
		]);
	}

	#[Route('/api/admin/menus/{id}/items/{itemId}', name: 'api_admin_menu_items_update', requirements: ['id' => '\d+', 'itemId' => '\d+'], methods: ['PUT'])]
	public function updateItem(
		int $id,
		int $itemId,
		Request $request,
		NavigationMenuRepository $menus,
		NavigationMenuItemRepository $items,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		NavigationMenuService $service,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'NavigationMenuItem', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$menu = $this->loadMenu($menus, $id);
		if (!$menu instanceof NavigationMenu) {
			return $this->json(['error' => 'Navigation menu not found'], Response::HTTP_NOT_FOUND);
		}
		if (0 === (int) $menu->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can modify global navigation menus.'], Response::HTTP_FORBIDDEN);
		}

		$item = $items->find($itemId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$item instanceof NavigationMenuItem || $item->getMenuId() !== $id) {
			return $this->json(['error' => 'Navigation menu item not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$permissionChecker->canAccess($user, 'NavigationMenuItem', 'write', $item)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$updated = $service->updateItem($menu, $item, $payload);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json($this->serializeItem($updated));
	}

	#[Route('/api/admin/menus/{id}/items/{itemId}', name: 'api_admin_menu_items_delete', requirements: ['id' => '\d+', 'itemId' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function deleteItem(
		int $id,
		int $itemId,
		Request $request,
		NavigationMenuRepository $menus,
		NavigationMenuItemRepository $items,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		NavigationMenuService $service,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'NavigationMenuItem', 'delete')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$menu = $this->loadMenu($menus, $id);
		if (!$menu instanceof NavigationMenu) {
			return $this->json(['error' => 'Navigation menu not found'], Response::HTTP_NOT_FOUND);
		}
		$item = $items->find($itemId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$item instanceof NavigationMenuItem || $item->getMenuId() !== $id) {
			return $this->json(['error' => 'Navigation menu item not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$permissionChecker->canAccess($user, 'NavigationMenuItem', 'delete', $item)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $menu->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can delete items from global navigation menus.'], Response::HTTP_FORBIDDEN);
		}

		$mode = $request->query->getString('mode', 'reject');
		try {
			$service->deleteItem($menu, $item, $mode);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json(['ok' => true, 'deleted' => $itemId]);
	}

	private function currentSiteId(): int
	{
		return SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
	}

	private function loadMenu(NavigationMenuRepository $menus, int $id): ?NavigationMenu
	{
		$siteId = $this->currentSiteId();
		$menu = $menus->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$menu instanceof NavigationMenu) {
			return null;
		}
		$menuSiteId = (int) $menu->getSiteId();
		if (0 !== $menuSiteId && $menuSiteId !== $siteId) {
			return null;
		}

		return $menu;
	}

	/** @return array<string,mixed> */
	private function serializeMenu(NavigationMenu $menu, int $itemCount): array
	{
		return [
			'id' => (int) $menu->getId(),
			'siteId' => (int) $menu->getSiteId(),
			'scope' => 0 === (int) $menu->getSiteId() ? 'global' : 'site',
			'name' => $menu->getName(),
			'slug' => $menu->getSlug(),
			'location' => $menu->getLocation(),
			'maxDepth' => $menu->getMaxDepth(),
			'description' => $menu->getDescription(),
			'itemCount' => $itemCount,
		];
	}

	/** @return array<string,mixed> */
	private function serializeItem(NavigationMenuItem $item): array
	{
		return [
			'id' => (int) $item->getId(),
			'menuId' => $item->getMenuId(),
			'parentId' => $item->getParentId(),
			'position' => $item->getPosition(),
			'itemType' => $item->getItemType()->value,
			'targetId' => $item->getTargetId(),
			'targetType' => $item->getTargetType(),
			'enabled' => $item->isEnabled(),
			'label' => $item->getRawLabel(),
			'url' => $item->getRawUrl(),
			'options' => $item->getOptions(),
		];
	}
}
