<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Navigation;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\NavigationMenu;
use iikiti\CMS\Entity\Object\NavigationMenuItem;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\NavigationMenuItemRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;

/**
 * Manages {@see NavigationMenu} and {@see NavigationMenuItem} lifecycle,
 * uniqueness registries, hierarchy/cycle/depth invariants, target validation,
 * and audit logging.
 */
final readonly class NavigationMenuService
{
	public const int MAX_DEPTH = 6;
	public const int DEFAULT_MAX_DEPTH = 4;
	public const int MAX_DYNAMIC_DEPTH = 4;
	public const int MAX_DYNAMIC_ITEMS = 100;
	public const int MAX_ITEMS_PER_MENU = 500;

	/** @var list<string> */
	private const array ALLOWED_REL_TOKENS = ['nofollow', 'noopener', 'noreferrer', 'sponsored', 'ugc'];

	/** @var list<string> */
	private const array ALLOWED_VISIBILITY = ['all', 'authenticated', 'anonymous'];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private NavigationMenuItemRepository $items,
		private DatabaseTableNameResolver $tableNames,
		private NavigationUrlValidator $urlValidator,
		private ?AuditRecorder $auditRecorder = null,
		private ?DatabaseCacheManager $cacheManager = null,
		private ?RenderedFragmentCache $renderedFragmentCache = null,
		private ?CacheTag $cacheTag = null,
	) {
	}

	/**
	 * @param string|array<string,mixed> $name
	 */
	public function createMenu(
		int $siteId,
		string|array $name,
		?string $slug,
		?string $location,
		?int $maxDepth,
		string $description,
		User $actor,
	): NavigationMenu {
		$normalizedName = $this->validateLocalizedOrPlainText($name, 'Menu name', true);
		$slugSeed = is_string($slug) && '' !== trim($slug) ? $slug : $this->extractFallbackText($normalizedName);
		$cleanSlug = $this->validateSlug($slugSeed, 64);
		$cleanLocation = null !== $location && '' !== trim($location) ? MenuLocationRegistry::validateSlug($location) : null;
		$cleanMaxDepth = null === $maxDepth ? self::DEFAULT_MAX_DEPTH : max(1, min(self::MAX_DEPTH, $maxDepth));

		$menu = new NavigationMenu();
		$menu->setProperties(new ArrayCollection());
		$menu->setSiteId($siteId);
		$menu->setCreatorId((int) ($actor->getId() ?? 0));
		$menu->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$menu->setSlug($cleanSlug);
		$menu->setLocation($cleanLocation);
		$menu->setMaxDepth($cleanMaxDepth);
		$menu->setName($normalizedName);
		if ('' !== trim($description)) {
			$menu->setDescription($description);
		}

		try {
			$this->entityManager->getConnection()->transactional(function () use ($menu, $siteId, $cleanSlug, $cleanLocation): void {
				$this->entityManager->persist($menu);
				$this->entityManager->flush();
				$menuId = (int) $menu->getId();
				$this->entityManager->getConnection()->executeStatement(
					$this->tableNames->qualifySql('INSERT INTO navigation_menu_slug_registry (site_id, menu_id, slug) VALUES (:siteId, :menuId, :slug)'),
					['siteId' => $siteId, 'menuId' => $menuId, 'slug' => $cleanSlug],
				);
				if (null !== $cleanLocation) {
					$this->entityManager->getConnection()->executeStatement(
						$this->tableNames->qualifySql('INSERT INTO navigation_menu_location_registry (site_id, menu_id, location) VALUES (:siteId, :menuId, :location)'),
						['siteId' => $siteId, 'menuId' => $menuId, 'location' => $cleanLocation],
					);
				}
			});
		} catch (UniqueConstraintViolationException $e) {
			throw new \DomainException(sprintf('Navigation menu slug "%s" or location "%s" already exists in this site.', $cleanSlug, $cleanLocation ?? ''), 409, $e);
		}

		$this->invalidateMenuCaches((int) $menu->getId(), $siteId);
		$this->auditRecorder?->record(
			summary: sprintf('Created navigation menu "%s" (%s)', $menu->getName(), $cleanSlug),
			action: 'created',
			objectType: 'NavigationMenu',
			objectId: $menu->getId(),
			afterState: ['slug' => $cleanSlug, 'location' => $cleanLocation, 'maxDepth' => $cleanMaxDepth],
			siteId: $siteId,
		);

		return $menu;
	}

	/**
	 * @param array<string,mixed> $updates
	 */
	public function updateMenu(NavigationMenu $menu, array $updates): NavigationMenu
	{
		$siteId = (int) $menu->getSiteId();
		$menuId = (int) $menu->getId();
		$before = [
			'slug' => $menu->getSlug(),
			'location' => $menu->getLocation(),
			'maxDepth' => $menu->getMaxDepth(),
			'name' => $menu->getName(),
		];

		$newSlug = $menu->getSlug();
		if (array_key_exists('slug', $updates) && is_string($updates['slug']) && '' !== trim($updates['slug'])) {
			$newSlug = $this->validateSlug($updates['slug'], 64);
		}

		$newLocation = $menu->getLocation();
		if (array_key_exists('location', $updates)) {
			$rawLoc = $updates['location'];
			$newLocation = is_string($rawLoc) && '' !== trim($rawLoc) ? MenuLocationRegistry::validateSlug($rawLoc) : null;
		}

		if (array_key_exists('name', $updates) && (is_string($updates['name']) || is_array($updates['name']))) {
			$menu->setName($this->validateLocalizedOrPlainText($updates['name'], 'Menu name', true));
		}
		if (array_key_exists('description', $updates) && is_string($updates['description'])) {
			$menu->setDescription($updates['description']);
		}
		if (array_key_exists('maxDepth', $updates) && is_numeric($updates['maxDepth'])) {
			$requestedMaxDepth = max(1, min(self::MAX_DEPTH, (int) $updates['maxDepth']));
			$currentMaxDepth = $this->computeCurrentTreeDepth($menuId, $siteId);
			if ($requestedMaxDepth < $currentMaxDepth) {
				throw new \InvalidArgumentException(sprintf('Cannot lower maxDepth to %d because existing items reach depth %d.', $requestedMaxDepth, $currentMaxDepth));
			}
			$menu->setMaxDepth($requestedMaxDepth);
		}

		$slugChanged = $newSlug !== $menu->getSlug();
		$locationChanged = $newLocation !== $menu->getLocation();
		$menu->setSlug($newSlug);
		$menu->setLocation($newLocation);

		try {
			$this->entityManager->getConnection()->transactional(function () use ($menuId, $siteId, $newSlug, $newLocation, $slugChanged, $locationChanged): void {
				if ($slugChanged && null !== $newSlug) {
					$this->entityManager->getConnection()->executeStatement(
						$this->tableNames->qualifySql('UPDATE navigation_menu_slug_registry SET slug = :slug WHERE menu_id = :menuId'),
						['slug' => $newSlug, 'menuId' => $menuId],
					);
				}
				if ($locationChanged) {
					$this->entityManager->getConnection()->executeStatement(
						$this->tableNames->qualifySql('DELETE FROM navigation_menu_location_registry WHERE menu_id = :menuId'),
						['menuId' => $menuId],
					);
					if (null !== $newLocation) {
						$this->entityManager->getConnection()->executeStatement(
							$this->tableNames->qualifySql('INSERT INTO navigation_menu_location_registry (site_id, menu_id, location) VALUES (:siteId, :menuId, :location)'),
							['siteId' => $siteId, 'menuId' => $menuId, 'location' => $newLocation],
						);
					}
				}
				$this->entityManager->flush();
			});
		} catch (UniqueConstraintViolationException $e) {
			throw new \DomainException('Navigation menu slug or location is already in use in this site.', 409, $e);
		}

		$this->invalidateMenuCaches($menuId, $siteId);
		$this->auditRecorder?->record(
			summary: sprintf('Updated navigation menu "%s" (%s)', $menu->getName(), (string) $menu->getSlug()),
			action: 'updated',
			objectType: 'NavigationMenu',
			objectId: $menuId,
			beforeState: $before,
			afterState: [
				'slug' => $menu->getSlug(),
				'location' => $menu->getLocation(),
				'maxDepth' => $menu->getMaxDepth(),
				'name' => $menu->getName(),
			],
			siteId: $siteId,
		);

		return $menu;
	}

	public function deleteMenu(NavigationMenu $menu): void
	{
		$menuId = (int) $menu->getId();
		$siteId = (int) $menu->getSiteId();
		$slug = (string) $menu->getSlug();
		$name = $menu->getName();

		$this->entityManager->getConnection()->transactional(function () use ($menu, $menuId, $siteId): void {
			foreach ($this->items->findByMenu($menuId, $siteId) as $item) {
				$this->entityManager->remove($item);
			}
			$this->entityManager->getConnection()->executeStatement(
				$this->tableNames->qualifySql('DELETE FROM navigation_menu_location_registry WHERE menu_id = :menuId'),
				['menuId' => $menuId],
			);
			$this->entityManager->getConnection()->executeStatement(
				$this->tableNames->qualifySql('DELETE FROM navigation_menu_slug_registry WHERE menu_id = :menuId'),
				['menuId' => $menuId],
			);
			$this->entityManager->remove($menu);
			$this->entityManager->flush();
		});

		$this->invalidateMenuCaches($menuId, $siteId);
		$this->auditRecorder?->record(
			summary: sprintf('Deleted navigation menu "%s" (%s)', $name, $slug),
			action: 'deleted',
			objectType: 'NavigationMenu',
			objectId: $menuId,
			beforeState: ['slug' => $slug, 'name' => $name],
			siteId: $siteId,
		);
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public function createItem(NavigationMenu $menu, array $data, User $actor): NavigationMenuItem
	{
		$menuId = (int) $menu->getId();
		$siteId = (int) $menu->getSiteId();

		$existingCount = count($this->items->findByMenu($menuId, $siteId));
		if ($existingCount >= self::MAX_ITEMS_PER_MENU) {
			throw new \InvalidArgumentException(sprintf('Navigation menu cannot exceed %d items.', self::MAX_ITEMS_PER_MENU));
		}

		$type = NavigationMenuItemType::tryFrom((string) ($data['itemType'] ?? $data['type'] ?? NavigationMenuItemType::CUSTOM_URL->value));
		if (null === $type) {
			throw new \InvalidArgumentException('Unsupported navigation menu item type.');
		}

		$parentId = isset($data['parentId']) && is_numeric($data['parentId']) && (int) $data['parentId'] > 0 ? (int) $data['parentId'] : null;
		$position = isset($data['position']) && is_numeric($data['position']) ? max(0, (int) $data['position']) : 0;
		$enabled = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true;

		$item = new NavigationMenuItem();
		$item->setProperties(new ArrayCollection());
		$item->setSiteId($siteId);
		$item->setCreatorId((int) ($actor->getId() ?? 0));
		$item->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$item->setMenuId($menuId);
		$item->setParentId($parentId);
		$item->setPosition($position);
		$item->setItemType($type);
		$item->setEnabled($enabled);

		$this->applyItemPayload($menu, $item, $type, $data, true);
		$this->assertValidParent($menu, $item, $parentId);

		$this->entityManager->persist($item);
		$this->entityManager->flush();

		$this->invalidateMenuCaches($menuId, $siteId);
		$this->auditRecorder?->record(
			summary: sprintf('Added %s item to navigation menu "%s"', $type->value, (string) $menu->getSlug()),
			action: 'created',
			objectType: 'NavigationMenuItem',
			objectId: $item->getId(),
			afterState: ['menuId' => $menuId, 'itemType' => $type->value, 'parentId' => $parentId],
			siteId: $siteId,
		);

		return $item;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public function updateItem(NavigationMenu $menu, NavigationMenuItem $item, array $data): NavigationMenuItem
	{
		$menuId = (int) $menu->getId();
		$siteId = (int) $menu->getSiteId();
		if ($item->getMenuId() !== $menuId) {
			throw new \InvalidArgumentException('Menu item does not belong to the specified navigation menu.');
		}

		$before = [
			'itemType' => $item->getItemType()->value,
			'parentId' => $item->getParentId(),
			'targetId' => $item->getTargetId(),
			'url' => $item->getRawUrl(),
			'enabled' => $item->isEnabled(),
			'visibility' => $item->getOptions()['visibility'] ?? 'all',
		];

		$type = $item->getItemType();
		$typeChanged = false;
		if (isset($data['itemType']) || isset($data['type'])) {
			$parsed = NavigationMenuItemType::tryFrom((string) ($data['itemType'] ?? $data['type']));
			if (null === $parsed) {
				throw new \InvalidArgumentException('Unsupported navigation menu item type.');
			}
			$typeChanged = $parsed !== $type;
			$type = $parsed;
			$item->setItemType($type);
		}

		if (array_key_exists('parentId', $data)) {
			$parentId = is_numeric($data['parentId']) && (int) $data['parentId'] > 0 ? (int) $data['parentId'] : null;
			$this->assertValidParent($menu, $item, $parentId);
			$item->setParentId($parentId);
		}
		if (array_key_exists('position', $data) && is_numeric($data['position'])) {
			$item->setPosition(max(0, (int) $data['position']));
		}
		if (array_key_exists('enabled', $data)) {
			$item->setEnabled((bool) $data['enabled']);
		}

		$this->applyItemPayload($menu, $item, $type, $data, $typeChanged);
		$this->entityManager->flush();

		$this->invalidateMenuCaches($menuId, $siteId);
		$this->auditRecorder?->record(
			summary: sprintf('Updated item #%d in navigation menu "%s"', (int) $item->getId(), (string) $menu->getSlug()),
			action: 'updated',
			objectType: 'NavigationMenuItem',
			objectId: $item->getId(),
			beforeState: $before,
			afterState: [
				'menuId' => $menuId,
				'itemType' => $item->getItemType()->value,
				'parentId' => $item->getParentId(),
				'targetId' => $item->getTargetId(),
				'url' => $item->getRawUrl(),
				'enabled' => $item->isEnabled(),
				'visibility' => $item->getOptions()['visibility'] ?? 'all',
			],
			siteId: $siteId,
		);

		return $item;
	}

	/**
	 * Deletes a menu item. `$childMode`:
	 * - `reject` (default): throws 409 DomainException if item has children.
	 * - `cascade`: deletes item and all descendants.
	 * - `reparent`: promotes direct children to `$item->getParentId()`.
	 */
	public function deleteItem(NavigationMenu $menu, NavigationMenuItem $item, string $childMode = 'reject'): void
	{
		$menuId = (int) $menu->getId();
		$siteId = (int) $menu->getSiteId();
		$itemId = (int) $item->getId();

		if ($item->getMenuId() !== $menuId) {
			throw new \InvalidArgumentException('Menu item does not belong to the specified navigation menu.');
		}
		if (!in_array($childMode, ['reject', 'cascade', 'reparent'], true)) {
			throw new \InvalidArgumentException('Invalid child delete mode. Expected reject, cascade, or reparent.');
		}

		$allItems = $this->items->findByMenu($menuId, $siteId);
		$childrenByParent = [];
		foreach ($allItems as $candidate) {
			$pid = $candidate->getParentId();
			if (null !== $pid) {
				$childrenByParent[$pid][] = $candidate;
			}
		}

		$directChildren = $childrenByParent[$itemId] ?? [];
		if ([] !== $directChildren && 'reject' === $childMode) {
			throw new \DomainException('Menu item has child items. Specify mode=reparent or mode=cascade to delete.', 409);
		}

		$cascadedCount = 0;
		$this->entityManager->getConnection()->transactional(function () use ($item, $childMode, $directChildren, $childrenByParent, $allItems, &$cascadedCount): void {
			if ('reparent' === $childMode) {
				$newParentId = $item->getParentId();
				$maxSiblingPos = -1;
				foreach ($allItems as $candidate) {
					if ($candidate->getParentId() === $newParentId && $candidate->getId() !== $item->getId()) {
						$maxSiblingPos = max($maxSiblingPos, $candidate->getPosition());
					}
				}
				foreach ($directChildren as $child) {
					++$maxSiblingPos;
					$child->setParentId($newParentId);
					$child->setPosition($maxSiblingPos);
				}
			} elseif ('cascade' === $childMode) {
				$queue = $directChildren;
				while ([] !== $queue) {
					$descendant = array_shift($queue);
					++$cascadedCount;
					$descId = (int) $descendant->getId();
					foreach ($childrenByParent[$descId] ?? [] as $sub) {
						$queue[] = $sub;
					}
					$this->entityManager->remove($descendant);
				}
			}
			$this->entityManager->remove($item);
			$this->entityManager->flush();
		});

		$this->invalidateMenuCaches($menuId, $siteId);
		$this->auditRecorder?->record(
			summary: sprintf('Deleted item #%d from navigation menu "%s" (mode: %s)', $itemId, (string) $menu->getSlug(), $childMode),
			action: 'deleted',
			objectType: 'NavigationMenuItem',
			objectId: $itemId,
			details: ['menuId' => $menuId, 'childMode' => $childMode, 'cascadedCount' => $cascadedCount],
			siteId: $siteId,
		);
	}

	/**
	 * Atomically reparents and reorders items in a menu.
	 *
	 * @param list<array{id:int,parentId:?int,position:int}> $placements
	 */
	public function reorderItems(NavigationMenu $menu, array $placements): void
	{
		$menuId = (int) $menu->getId();
		$siteId = (int) $menu->getSiteId();
		$maxDepth = $menu->getMaxDepth();

		$existing = $this->items->findByMenu($menuId, $siteId);
		$byId = [];
		foreach ($existing as $item) {
			$byId[(int) $item->getId()] = $item;
		}

		$proposedParent = [];
		$proposedPosition = [];
		foreach ($placements as $entry) {
			$id = $entry['id'];
			if (!isset($byId[$id])) {
				throw new \InvalidArgumentException(sprintf('Menu item #%d does not belong to menu #%d.', $id, $menuId));
			}
			$parentId = null !== $entry['parentId'] && $entry['parentId'] > 0 ? $entry['parentId'] : null;
			if (null !== $parentId && !isset($byId[$parentId])) {
				throw new \InvalidArgumentException(sprintf('Parent item #%d does not belong to menu #%d.', $parentId, $menuId));
			}
			$proposedParent[$id] = $parentId;
			$proposedPosition[$id] = max(0, $entry['position']);
		}

		// Fill in unmentioned items with their current parent for cycle/depth validation.
		foreach ($byId as $id => $item) {
			if (!array_key_exists($id, $proposedParent)) {
				$proposedParent[$id] = $item->getParentId();
			}
		}

		// Cycle & max-depth validation across the full proposed tree.
		foreach (array_keys($byId) as $id) {
			$depth = 1;
			$visited = [$id => true];
			$cursor = $proposedParent[$id];
			while (null !== $cursor) {
				if (isset($visited[$cursor])) {
					throw new \InvalidArgumentException('Cycle detected in navigation menu hierarchy.');
				}
				$visited[$cursor] = true;
				++$depth;
				if ($depth > $maxDepth) {
					throw new \InvalidArgumentException(sprintf('Navigation menu depth exceeds maximum of %d.', $maxDepth));
				}
				$cursor = $proposedParent[$cursor] ?? null;
			}
		}

		$this->entityManager->getConnection()->transactional(function () use ($byId, $proposedParent, $proposedPosition): void {
			foreach ($proposedPosition as $id => $position) {
				$byId[$id]->setParentId($proposedParent[$id]);
				$byId[$id]->setPosition($position);
			}
			$this->entityManager->flush();
		});

		$this->invalidateMenuCaches($menuId, $siteId);
		$this->auditRecorder?->record(
			summary: sprintf('Reordered %d items in navigation menu "%s"', count($placements), (string) $menu->getSlug()),
			action: 'updated',
			objectType: 'NavigationMenu',
			objectId: $menuId,
			details: ['reorderedCount' => count($placements)],
			siteId: $siteId,
		);
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function applyItemPayload(
		NavigationMenu $menu,
		NavigationMenuItem $item,
		NavigationMenuItemType $type,
		array $data,
		bool $isCreate,
	): void {
		$siteId = (int) $menu->getSiteId();

		// Label handling (required for heading/custom_url, optional override for object/dynamic).
		if ($isCreate || array_key_exists('label', $data)) {
			$rawLabel = $data['label'] ?? '';
			$required = in_array($type, [NavigationMenuItemType::CUSTOM_URL, NavigationMenuItemType::HEADING], true);
			if (is_string($rawLabel) || is_array($rawLabel)) {
				$item->setLabel($this->validateLocalizedOrPlainText($rawLabel, 'Menu item label', $required));
			} elseif ($required) {
				throw new \InvalidArgumentException('Menu item label is required.');
			} else {
				$item->setLabel('');
			}
		}

		// Type-specific target / URL validation.
		switch ($type) {
			case NavigationMenuItemType::CUSTOM_URL:
				if ($isCreate || array_key_exists('url', $data)) {
					$rawUrl = $data['url'] ?? '';
					$item->setUrl($this->validateLocalizedOrPlainUrl($rawUrl));
				}
				$item->setTargetId(null);
				$item->setTargetType(null);
				break;

			case NavigationMenuItemType::HEADING:
				$item->setUrl(null);
				$item->setTargetId(null);
				$item->setTargetType(null);
				break;

			case NavigationMenuItemType::OBJECT:
				if ($isCreate || array_key_exists('targetId', $data)) {
					$targetId = isset($data['targetId']) && is_numeric($data['targetId']) ? (int) $data['targetId'] : 0;
					if ($targetId <= 0) {
						throw new \InvalidArgumentException('Object menu items require a valid targetId.');
					}
					$target = $this->loadAndValidateTarget($targetId, $siteId, [Page::class, CustomContentEntry::class, TaxonomyTerm::class]);
					$item->setTargetId($targetId);
					$item->setTargetType($this->resolveTargetTypeDiscriminator($target));
				}
				$item->setUrl(null);
				break;

			case NavigationMenuItemType::PAGE_TREE:
				if ($isCreate || array_key_exists('targetId', $data)) {
					$targetId = isset($data['targetId']) && is_numeric($data['targetId']) && (int) $data['targetId'] > 0 ? (int) $data['targetId'] : null;
					if (null !== $targetId) {
						$this->loadAndValidateTarget($targetId, $siteId, [Page::class]);
					}
					$item->setTargetId($targetId);
					$item->setTargetType('page');
				}
				$item->setUrl(null);
				break;

			case NavigationMenuItemType::TAXONOMY_TERMS:
				if ($isCreate || array_key_exists('targetId', $data)) {
					$targetId = isset($data['targetId']) && is_numeric($data['targetId']) ? (int) $data['targetId'] : 0;
					if ($targetId <= 0) {
						throw new \InvalidArgumentException('Taxonomy terms menu items require a valid taxonomy targetId.');
					}
					$this->loadAndValidateTarget($targetId, $siteId, [Taxonomy::class]);
					$item->setTargetId($targetId);
					$item->setTargetType('taxonomy');
				}
				$item->setUrl(null);
				break;
		}

		// Options sanitization.
		if ($isCreate || array_key_exists('options', $data)) {
			$rawOptions = is_array($data['options'] ?? null) ? $data['options'] : [];
			$item->setOptions($this->sanitizeOptions($rawOptions));
		}
	}

	/**
	 * @param list<class-string<DbObject>> $allowedClasses
	 */
	private function loadAndValidateTarget(int $targetId, int $menuSiteId, array $allowedClasses): DbObject
	{
		$target = $this->entityManager->find(DbObject::class, $targetId);
		if (!$target instanceof DbObject) {
			throw new \InvalidArgumentException('Invalid or inaccessible navigation target.');
		}

		$targetSiteId = (int) $target->getSiteId();
		$isGlobalTaxonomyTarget = ($target instanceof Taxonomy || $target instanceof TaxonomyTerm) && 0 === $targetSiteId;
		if ($menuSiteId > 0 && $targetSiteId !== $menuSiteId && !$isGlobalTaxonomyTarget) {
			throw new \InvalidArgumentException('Invalid or inaccessible navigation target.');
		}
		if (0 === $menuSiteId && $targetSiteId > 0) {
			throw new \InvalidArgumentException('Global navigation menus cannot link to site-specific objects.');
		}

		$matched = false;
		foreach ($allowedClasses as $class) {
			if ($target instanceof $class) {
				$matched = true;
				break;
			}
		}
		if (!$matched) {
			throw new \InvalidArgumentException('Invalid or inaccessible navigation target.');
		}

		return $target;
	}

	private function resolveTargetTypeDiscriminator(DbObject $target): string
	{
		if ($target instanceof Page) {
			return 'page';
		}
		if ($target instanceof CustomContentEntry) {
			return 'customcontententry';
		}
		if ($target instanceof TaxonomyTerm) {
			return 'taxonomyterm';
		}
		if ($target instanceof Taxonomy) {
			return 'taxonomy';
		}

		return strtolower((new \ReflectionClass($target))->getShortName());
	}

	/**
	 * @param array<string,mixed> $raw
	 *
	 * @return array<string,mixed>
	 */
	private function sanitizeOptions(array $raw): array
	{
		$options = [];
		$options['openInNewTab'] = (bool) ($raw['openInNewTab'] ?? false);

		if (is_string($raw['rel'] ?? null) && '' !== trim($raw['rel'])) {
			$split = preg_split('/\s+/', strtolower(trim($raw['rel'])));
			$tokens = is_array($split) ? $split : [];
			$safeTokens = array_values(array_unique(array_filter(
				$tokens,
				static fn (string $t): bool => in_array($t, self::ALLOWED_REL_TOKENS, true),
			)));
			if ([] !== $safeTokens) {
				$options['rel'] = implode(' ', $safeTokens);
			}
		}

		if (is_string($raw['cssClass'] ?? null) && '' !== trim($raw['cssClass'])) {
			$css = trim($raw['cssClass']);
			if (1 !== preg_match('/^[a-zA-Z0-9 _-]{1,128}$/', $css)) {
				throw new \InvalidArgumentException('cssClass may only contain letters, numbers, spaces, hyphens, and underscores (max 128 chars).');
			}
			$options['cssClass'] = $css;
		}

		if (is_string($raw['icon'] ?? null) && '' !== trim($raw['icon'])) {
			$icon = trim($raw['icon']);
			if (strlen($icon) > 64 || 1 !== preg_match('/^[a-zA-Z0-9:_-]{1,64}$/', $icon)) {
				throw new \InvalidArgumentException('Invalid icon identifier.');
			}
			$options['icon'] = $icon;
		}

		if (is_string($raw['ariaLabel'] ?? null) && '' !== trim($raw['ariaLabel'])) {
			$aria = trim($raw['ariaLabel']);
			if (mb_strlen($aria) > 255) {
				throw new \InvalidArgumentException('ariaLabel must be at most 255 characters.');
			}
			$options['ariaLabel'] = $aria;
		}

		$visibility = strtolower(trim((string) ($raw['visibility'] ?? 'all')));
		if (!in_array($visibility, self::ALLOWED_VISIBILITY, true)) {
			throw new \InvalidArgumentException('Visibility must be one of: all, authenticated, anonymous.');
		}
		$options['visibility'] = $visibility;

		if (isset($raw['maxDepth']) && is_numeric($raw['maxDepth'])) {
			$options['maxDepth'] = max(1, min(self::MAX_DYNAMIC_DEPTH, (int) $raw['maxDepth']));
		}
		if (isset($raw['maxItems']) && is_numeric($raw['maxItems'])) {
			$options['maxItems'] = max(1, min(self::MAX_DYNAMIC_ITEMS, (int) $raw['maxItems']));
		}
		if (array_key_exists('includeRoot', $raw)) {
			$options['includeRoot'] = (bool) $raw['includeRoot'];
		}
		if (isset($raw['urlPattern']) && is_string($raw['urlPattern']) && '' !== trim($raw['urlPattern'])) {
			$options['urlPattern'] = $this->urlValidator->validateUrlPattern($raw['urlPattern']);
		}

		return $options;
	}

	private function assertValidParent(NavigationMenu $menu, NavigationMenuItem $item, ?int $parentId): void
	{
		if (null === $parentId) {
			return;
		}

		$itemId = (int) ($item->getId() ?? 0);
		if ($itemId > 0 && $parentId === $itemId) {
			throw new \InvalidArgumentException('A menu item cannot be its own parent.');
		}

		$menuId = (int) $menu->getId();
		$siteId = (int) $menu->getSiteId();
		$maxDepth = $menu->getMaxDepth();
		$subtreeHeight = $itemId > 0 ? $this->computeSubtreeHeight($menuId, $siteId, $itemId) : 0;
		$depth = 1 + $subtreeHeight;
		$visited = $itemId > 0 ? [$itemId => true] : [];
		$cursorId = $parentId;
		$isDirectParent = true;

		while (null !== $cursorId) {
			if (isset($visited[$cursorId])) {
				throw new \InvalidArgumentException('Cycle detected in navigation menu hierarchy.');
			}
			$visited[$cursorId] = true;
			++$depth;
			if ($depth > $maxDepth) {
				throw new \InvalidArgumentException(sprintf('Navigation menu depth exceeds maximum of %d.', $maxDepth));
			}

			$parent = $this->items->find($cursorId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$parent instanceof NavigationMenuItem || $parent->getMenuId() !== $menuId) {
				throw new \InvalidArgumentException('Parent menu item does not belong to this navigation menu.');
			}
			if ($isDirectParent && in_array($parent->getItemType(), [NavigationMenuItemType::PAGE_TREE, NavigationMenuItemType::TAXONOMY_TERMS], true)) {
				throw new \InvalidArgumentException('Dynamic menu items (page_tree, taxonomy_terms) cannot have static child items.');
			}
			$isDirectParent = false;
			$cursorId = $parent->getParentId();
		}
	}

	private function computeSubtreeHeight(int $menuId, int $siteId, int $rootId): int
	{
		$all = $this->items->findByMenu($menuId, $siteId);
		/** @var array<int, list<int>> $children */
		$children = [];
		foreach ($all as $candidate) {
			$pid = $candidate->getParentId();
			$cid = (int) ($candidate->getId() ?? 0);
			if (null !== $pid && $cid > 0) {
				$children[$pid][] = $cid;
			}
		}

		$maxHeight = 0;
		$stack = [[$rootId, 0]];
		$visited = [$rootId => true];
		while ([] !== $stack) {
			[$nodeId, $height] = array_pop($stack);
			if ($height > $maxHeight) {
				$maxHeight = $height;
			}
			foreach ($children[$nodeId] ?? [] as $childId) {
				if (isset($visited[$childId])) {
					continue;
				}
				$visited[$childId] = true;
				$stack[] = [$childId, $height + 1];
			}
		}

		return $maxHeight;
	}

	private function computeCurrentTreeDepth(int $menuId, int $siteId): int
	{
		$all = $this->items->findByMenu($menuId, $siteId);
		if ([] === $all) {
			return 0;
		}
		/** @var array<int, ?int> $parents */
		$parents = [];
		foreach ($all as $item) {
			$id = (int) ($item->getId() ?? 0);
			if ($id > 0) {
				$parents[$id] = $item->getParentId();
			}
		}
		$maxDepth = 1;
		foreach (array_keys($parents) as $id) {
			$depth = 1;
			$visited = [$id => true];
			$cursor = $parents[$id];
			while (null !== $cursor && isset($parents[$cursor]) && !isset($visited[$cursor])) {
				$visited[$cursor] = true;
				++$depth;
				$cursor = $parents[$cursor];
			}
			if ($depth > $maxDepth) {
				$maxDepth = $depth;
			}
		}

		return $maxDepth;
	}

	private function validateSlug(string $raw, int $maxLength): string
	{
		$slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $raw) ?? '', '-'));
		if ('' === $slug || strlen($slug) > $maxLength || 1 !== preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
			throw new \InvalidArgumentException(sprintf('Slug must be lowercase alphanumeric/hyphens (1-%d chars).', $maxLength));
		}

		return $slug;
	}

	/**
	 * @param string|array<string,mixed> $value
	 *
	 * @return string|array<string,mixed>
	 */
	private function validateLocalizedOrPlainText(string|array $value, string $fieldName, bool $required): string|array
	{
		if (is_string($value)) {
			$clean = trim($value);
			if ($required && '' === $clean) {
				throw new \InvalidArgumentException(sprintf('%s is required.', $fieldName));
			}
			if (mb_strlen($clean) > 255) {
				throw new \InvalidArgumentException(sprintf('%s must be at most 255 characters.', $fieldName));
			}

			return $clean;
		}

		$hasNonEmpty = false;
		$isWrapped = is_array($value['translations'] ?? null);
		$translations = $isWrapped ? $value['translations'] : $value;
		$cleaned = [];
		foreach ($translations as $locale => $text) {
			if (!is_string($locale) || !is_string($text)) {
				continue;
			}
			$clean = trim($text);
			if (mb_strlen($clean) > 255) {
				throw new \InvalidArgumentException(sprintf('%s for locale "%s" exceeds 255 characters.', $fieldName, $locale));
			}
			if ('' !== $clean) {
				$hasNonEmpty = true;
				$cleaned[$locale] = $clean;
			}
		}

		if ($required && !$hasNonEmpty) {
			throw new \InvalidArgumentException(sprintf('%s must contain at least one non-empty translation.', $fieldName));
		}

		return $isWrapped ? ['translations' => $cleaned] : $cleaned;
	}

	/**
	 * @return string|array<string,mixed>
	 */
	private function validateLocalizedOrPlainUrl(mixed $value): string|array
	{
		if (is_string($value)) {
			return $this->urlValidator->validateUrl($value);
		}
		if (is_array($value)) {
			$isWrapped = is_array($value['translations'] ?? null);
			$translations = $isWrapped ? $value['translations'] : $value;
			$cleaned = [];
			foreach ($translations as $locale => $url) {
				if (!is_string($locale) || !is_string($url) || '' === trim($url)) {
					continue;
				}
				$cleaned[$locale] = $this->urlValidator->validateUrl($url);
			}
			if ([] === $cleaned) {
				throw new \InvalidArgumentException('Custom URL item must specify at least one valid URL.');
			}

			return $isWrapped ? ['translations' => $cleaned] : $cleaned;
		}

		throw new \InvalidArgumentException('Custom URL item requires a valid URL.');
	}

	/** @param string|array<string,mixed> $value */
	private function extractFallbackText(string|array $value): string
	{
		if (is_string($value)) {
			return $value;
		}
		$translations = is_array($value['translations'] ?? null) ? $value['translations'] : $value;
		foreach ($translations as $text) {
			if (is_string($text) && '' !== trim($text)) {
				return trim($text);
			}
		}

		return '';
	}

	private function invalidateMenuCaches(int $menuId, int $siteId): void
	{
		$this->cacheManager?->invalidate(NavigationMenu::class);
		$this->cacheManager?->invalidate(NavigationMenuItem::class);
		if (null === $this->renderedFragmentCache) {
			return;
		}
		$tagFactory = $this->cacheTag ?? new CacheTag('');
		$tags = [];
		if ($menuId > 0) {
			$tags[] = $tagFactory->object($menuId);
		}
		if ($siteId > 0) {
			$tags[] = $tagFactory->listing($siteId, 'menu');
		} else {
			$tags[] = RenderedFragmentCache::CMS_DEPENDENCY_TAG;
		}
		$this->renderedFragmentCache->invalidateTags($tags);
	}
}
