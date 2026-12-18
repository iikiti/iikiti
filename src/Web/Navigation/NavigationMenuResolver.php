<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Navigation;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewContext;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\NavigationMenu;
use iikiti\CMS\Entity\Object\NavigationMenuItem;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\NavigationMenuItemRepository;
use iikiti\CMS\Repository\Object\NavigationMenuRepository;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Repository\Object\TaxonomyTermRepository;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Service\LocalizedPropertyResolver;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Value\LocaleTag;
use Uri\Rfc3986\Uri;

/**
 * Resolves a {@see NavigationMenu} into a render-ready hierarchical tree with:
 * - single-batch target loading (no N+1)
 * - defense-in-depth tenant isolation and live publish/access filtering
 * - bounded dynamic `page_tree` and `taxonomy_terms` expansion (`MAX_RESOLVED_NODES = 250`)
 * - localized label/URL resolution and active-trail calculation
 * - edge/fragment cache tag collection and personalization signaling
 */
final readonly class NavigationMenuResolver
{
	public const int MAX_RESOLVED_NODES = 250;
	public const int MAX_EVALUATED_CANDIDATES = 1000;

	public function __construct(
		private NavigationMenuRepository $menus,
		private NavigationMenuItemRepository $items,
		private EntityManagerInterface $entityManager,
		private NavigationUrlValidator $urlValidator,
		private ContentObjectAccessGuard $accessGuard,
		private ?SectionAccessEvaluator $sectionAccessEvaluator = null,
		private ?PageRepository $pages = null,
		private ?TaxonomyTermRepository $taxonomyTerms = null,
		private ?LocalizedPropertyResolver $localizedProperties = null,
		private ?CacheTag $cacheTag = null,
		private ?ReleasePreviewContext $releasePreview = null,
	) {
	}

	public function resolveBySlug(
		string $slug,
		?Site $site = null,
		?string $locale = null,
		?User $user = null,
		?string $currentPath = null,
		?int $maxDepthOverride = null,
		bool $publicOnly = false,
		?\DateTimeImmutable $at = null,
	): ?ResolvedNavigationMenu {
		$siteId = (int) ($site?->getId() ?? 0);
		$menu = $this->menus->findBySlugForSite($slug, $siteId);
		if (!$menu instanceof NavigationMenu) {
			if (true === $this->releasePreview?->isActive()) {
				$overlay = $this->releasePreview->getOverlay()?->getNavigationMenuOverlay(null, $slug);
				if (null !== $overlay) {
					return $this->resolveStagedOverlayMenu(0, $slug, null, $overlay, $site, $publicOnly, $user);
				}
			}

			return null;
		}

		return $this->resolveMenu($menu, $site, $locale, $user, $currentPath, $maxDepthOverride, $publicOnly, $at);
	}

	public function resolveByLocation(
		string $location,
		?Site $site = null,
		?string $locale = null,
		?User $user = null,
		?string $currentPath = null,
		?int $maxDepthOverride = null,
		bool $publicOnly = false,
		?\DateTimeImmutable $at = null,
	): ?ResolvedNavigationMenu {
		$siteId = (int) ($site?->getId() ?? 0);
		$menu = $this->menus->findByLocationForSite($location, $siteId);
		if (!$menu instanceof NavigationMenu) {
			return null;
		}

		return $this->resolveMenu($menu, $site, $locale, $user, $currentPath, $maxDepthOverride, $publicOnly, $at);
	}

	public function resolveMenu(
		NavigationMenu $menu,
		?Site $site = null,
		?string $locale = null,
		?User $user = null,
		?string $currentPath = null,
		?int $maxDepthOverride = null,
		bool $publicOnly = false,
		?\DateTimeImmutable $at = null,
	): ResolvedNavigationMenu {
		$menuId = (int) ($menu->getId() ?? 0);
		$renderSiteId = (int) ($site?->getId() ?? $menu->getSiteId());
		$effectiveUser = $publicOnly ? null : $user;
		$maxDepth = null !== $maxDepthOverride ? max(1, min($menu->getMaxDepth(), $maxDepthOverride)) : $menu->getMaxDepth();
		$normalizedCurrentPath = null !== $currentPath ? $this->normalizePath($currentPath) : null;
		$localeTag = null !== $locale && '' !== trim($locale) ? LocaleTag::tryFromString($locale) : null;

		$cacheTagFactory = $this->cacheTag ?? new CacheTag('');
		/** @var array<string, true> $tags */
		$tags = [];
		if ($menuId > 0) {
			$tags[$cacheTagFactory->object($menuId)] = true;
		}
		if ($renderSiteId > 0) {
			$tags[$cacheTagFactory->listing($renderSiteId, 'menu')] = true;
		}

		$menuName = $this->resolveLocalizedStringProperty($menu, 'name', $localeTag) ?? $menu->getName();

		// Intranet-mode sites fail closed for public/anonymous/Delivery requests.
		if (($publicOnly || null === $effectiveUser) && IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return new ResolvedNavigationMenu(
				id: $menuId,
				slug: (string) $menu->getSlug(),
				name: $menuName,
				location: $menu->getLocation(),
				items: [],
				cacheTags: array_keys($tags),
				isPersonalized: true,
			);
		}

		if (true === $this->releasePreview?->isActive()) {
			$overlay = $this->releasePreview->getOverlay()?->getNavigationMenuOverlay($menuId > 0 ? $menuId : null, $menu->getSlug());
			if (null !== $overlay) {
				return $this->resolveStagedOverlayMenu($menuId, (string) $menu->getSlug(), $menu->getLocation(), $overlay, $site, $publicOnly, $user);
			}
		}

		$rawItems = $this->items->findByMenu($menuId, (int) $menu->getSiteId());
		$targetsById = $this->batchLoadTargets($rawItems);

		/** @var array<int, list<NavigationMenuItem>> $childrenByParent */
		$childrenByParent = [];
		/** @var list<NavigationMenuItem> $roots */
		$roots = [];
		foreach ($rawItems as $item) {
			$pid = $item->getParentId();
			if (null === $pid) {
				$roots[] = $item;
			} else {
				$childrenByParent[$pid][] = $item;
			}
		}

		$nodeBudget = self::MAX_RESOLVED_NODES;
		$candidateBudget = self::MAX_EVALUATED_CANDIDATES;
		$isPersonalized = false;
		/** @var array<int, list<Page>> $sitePagesCache */
		$sitePagesCache = [];
		$resolvedItems = $this->buildBranch(
			items: $roots,
			childrenByParent: $childrenByParent,
			targetsById: $targetsById,
			site: $site,
			renderSiteId: $renderSiteId,
			locale: $locale,
			localeTag: $localeTag,
			user: $effectiveUser,
			publicOnly: $publicOnly,
			at: $at,
			currentPath: $normalizedCurrentPath,
			rawCurrentPath: $currentPath,
			depth: 1,
			maxDepth: $maxDepth,
			nodeBudget: $nodeBudget,
			candidateBudget: $candidateBudget,
			sitePagesCache: $sitePagesCache,
			tags: $tags,
			cacheTagFactory: $cacheTagFactory,
			isPersonalized: $isPersonalized,
			visitedIds: [],
		);

		return new ResolvedNavigationMenu(
			id: $menuId,
			slug: (string) $menu->getSlug(),
			name: $menuName,
			location: $menu->getLocation(),
			items: $resolvedItems,
			cacheTags: array_keys($tags),
			isPersonalized: $isPersonalized,
		);
	}

	/**
	 * @param list<NavigationMenuItem> $items
	 *
	 * @return array<int, DbObject>
	 */
	private function batchLoadTargets(array $items): array
	{
		$targetIds = [];
		foreach ($items as $item) {
			$tid = $item->getTargetId();
			if (null !== $tid && $tid > 0) {
				$targetIds[$tid] = $tid;
			}
		}
		if ([] === $targetIds) {
			return [];
		}

		$qb = $this->entityManager->createQueryBuilder();
		/** @var list<DbObject> $objects */
		$objects = $qb->select('o', 'p')->
			from(DbObject::class, 'o')->
			leftJoin('o.properties', 'p')->
			where('o.id IN (:ids)')->
			setParameter('ids', array_values($targetIds))->
			getQuery()->
			getResult();

		$map = [];
		$taxonomyIdsToPreload = [];
		foreach ($objects as $obj) {
			$id = $obj->getId();
			if (null !== $id) {
				$map[(int) $id] = $obj;
			}
			if ($obj instanceof TaxonomyTerm) {
				$taxId = $obj->getTaxonomyId();
				if ($taxId > 0 && !isset($map[$taxId])) {
					$taxonomyIdsToPreload[$taxId] = $taxId;
				}
			}
		}

		if ([] !== $taxonomyIdsToPreload) {
			$taxQb = $this->entityManager->createQueryBuilder();
			/** @var list<Taxonomy> $taxonomies */
			$taxonomies = $taxQb->select('t')->
				from(Taxonomy::class, 't')->
				where('t.id IN (:ids)')->
				setParameter('ids', array_values($taxonomyIdsToPreload))->
				getQuery()->
				getResult();
			foreach ($taxonomies as $tax) {
				$tid = $tax->getId();
				if (null !== $tid) {
					$map[(int) $tid] = $tax;
				}
			}
		}

		return $map;
	}

	/**
	 * @param list<NavigationMenuItem>             $items
	 * @param array<int, list<NavigationMenuItem>> $childrenByParent
	 * @param array<int, DbObject>                 $targetsById
	 * @param array<int, list<Page>>               $sitePagesCache
	 * @param array<string, true>                  $tags
	 * @param array<int, true>                     $visitedIds
	 *
	 * @return list<ResolvedNavigationMenuItem>
	 */
	private function buildBranch(
		array $items,
		array $childrenByParent,
		array $targetsById,
		?Site $site,
		int $renderSiteId,
		?string $locale,
		?LocaleTag $localeTag,
		?User $user,
		bool $publicOnly,
		?\DateTimeImmutable $at,
		?string $currentPath,
		?string $rawCurrentPath,
		int $depth,
		int $maxDepth,
		int &$nodeBudget,
		int &$candidateBudget,
		array &$sitePagesCache,
		array &$tags,
		CacheTag $cacheTagFactory,
		bool &$isPersonalized,
		array $visitedIds,
	): array {
		if ($depth > $maxDepth || $nodeBudget <= 0) {
			return [];
		}

		$resolved = [];
		foreach ($items as $item) {
			if ($nodeBudget <= 0) {
				break;
			}
			if (!$item->isEnabled()) {
				continue;
			}

			$itemId = (int) ($item->getId() ?? 0);
			if ($itemId > 0) {
				if (isset($visitedIds[$itemId])) {
					continue;
				}
				$visitedIds[$itemId] = true;
			}

			$options = $item->getOptions();
			$visibility = strtolower((string) ($options['visibility'] ?? 'all'));
			if ('authenticated' === $visibility || 'anonymous' === $visibility) {
				$isPersonalized = true;
			}
			if ('authenticated' === $visibility && null === $user) {
				continue;
			}
			if ('anonymous' === $visibility && null !== $user) {
				continue;
			}

			$type = $item->getItemType();
			if (NavigationMenuItemType::PAGE_TREE === $type) {
				$expanded = $this->expandPageTree(
					item: $item,
					targetsById: $targetsById,
					site: $site,
					renderSiteId: $renderSiteId,
					locale: $locale,
					user: $user,
					publicOnly: $publicOnly,
					at: $at,
					currentPath: $currentPath,
					rawCurrentPath: $rawCurrentPath,
					currentDepth: $depth,
					menuMaxDepth: $maxDepth,
					nodeBudget: $nodeBudget,
					candidateBudget: $candidateBudget,
					sitePagesCache: $sitePagesCache,
					tags: $tags,
					cacheTagFactory: $cacheTagFactory,
					isPersonalized: $isPersonalized,
				);
				foreach ($expanded as $node) {
					$resolved[] = $node;
				}
				continue;
			}

			if (NavigationMenuItemType::TAXONOMY_TERMS === $type) {
				$expanded = $this->expandTaxonomyTerms(
					item: $item,
					targetsById: $targetsById,
					site: $site,
					renderSiteId: $renderSiteId,
					user: $user,
					publicOnly: $publicOnly,
					at: $at,
					currentPath: $currentPath,
					rawCurrentPath: $rawCurrentPath,
					currentDepth: $depth,
					menuMaxDepth: $maxDepth,
					nodeBudget: $nodeBudget,
					tags: $tags,
					cacheTagFactory: $cacheTagFactory,
					isPersonalized: $isPersonalized,
				);
				foreach ($expanded as $node) {
					$resolved[] = $node;
				}
				continue;
			}

			$nodeData = $this->resolveSingleItem(
				item: $item,
				type: $type,
				targetsById: $targetsById,
				site: $site,
				renderSiteId: $renderSiteId,
				locale: $locale,
				localeTag: $localeTag,
				user: $user,
				publicOnly: $publicOnly,
				at: $at,
				tags: $tags,
				cacheTagFactory: $cacheTagFactory,
				isPersonalized: $isPersonalized,
			);
			if (null === $nodeData) {
				continue;
			}

			--$nodeBudget;
			$children = $depth < $maxDepth && isset($childrenByParent[$itemId]) ?
				$this->buildBranch(
					items: $childrenByParent[$itemId],
					childrenByParent: $childrenByParent,
					targetsById: $targetsById,
					site: $site,
					renderSiteId: $renderSiteId,
					locale: $locale,
					localeTag: $localeTag,
					user: $user,
					publicOnly: $publicOnly,
					at: $at,
					currentPath: $currentPath,
					rawCurrentPath: $rawCurrentPath,
					depth: $depth + 1,
					maxDepth: $maxDepth,
					nodeBudget: $nodeBudget,
					candidateBudget: $candidateBudget,
					sitePagesCache: $sitePagesCache,
					tags: $tags,
					cacheTagFactory: $cacheTagFactory,
					isPersonalized: $isPersonalized,
					visitedIds: $visitedIds,
				) :
				[];

			$url = $nodeData['url'];
			$isActive = null !== $currentPath && null !== $url && $this->isExactPathMatch($url, $currentPath, $rawCurrentPath);
			$isActiveTrail = $isActive || $this->anyChildActive($children);

			$openInNewTab = (bool) ($options['openInNewTab'] ?? false);
			$rel = $this->buildRel((string) ($options['rel'] ?? ''), $openInNewTab);

			$resolved[] = new ResolvedNavigationMenuItem(
				id: (string) $itemId,
				type: $type->value,
				label: $nodeData['label'],
				url: $url,
				targetId: $nodeData['targetId'],
				targetType: $nodeData['targetType'],
				openInNewTab: $openInNewTab,
				rel: $rel,
				cssClass: is_string($options['cssClass'] ?? null) ? $options['cssClass'] : '',
				icon: is_string($options['icon'] ?? null) && '' !== $options['icon'] ? $options['icon'] : null,
				ariaLabel: is_string($options['ariaLabel'] ?? null) && '' !== $options['ariaLabel'] ? $options['ariaLabel'] : null,
				active: $isActive,
				activeTrail: $isActiveTrail,
				children: $children,
			);
		}

		return $resolved;
	}

	/**
	 * @param array<int, DbObject> $targetsById
	 * @param array<string, true>  $tags
	 *
	 * @return array{label:string,url:?string,targetId:?int,targetType:?string}|null
	 */
	private function resolveSingleItem(
		NavigationMenuItem $item,
		NavigationMenuItemType $type,
		array $targetsById,
		?Site $site,
		int $renderSiteId,
		?string $locale,
		?LocaleTag $localeTag,
		?User $user,
		bool $publicOnly,
		?\DateTimeImmutable $at,
		array &$tags,
		CacheTag $cacheTagFactory,
		bool &$isPersonalized,
	): ?array {
		$explicitLabel = $this->resolveLocalizedStringProperty($item, 'label', $localeTag);

		if (NavigationMenuItemType::HEADING === $type) {
			if (null === $explicitLabel || '' === $explicitLabel) {
				return null;
			}

			return ['label' => $explicitLabel, 'url' => null, 'targetId' => null, 'targetType' => null];
		}

		if (NavigationMenuItemType::CUSTOM_URL === $type) {
			$rawUrl = $this->resolveLocalizedStringProperty($item, 'url', $localeTag);
			if (null === $rawUrl || '' === $rawUrl || null === $explicitLabel || '' === $explicitLabel) {
				return null;
			}
			try {
				$safeUrl = $this->urlValidator->validateUrl($rawUrl);
			} catch (\InvalidArgumentException) {
				return null;
			}

			return ['label' => $explicitLabel, 'url' => $safeUrl, 'targetId' => null, 'targetType' => null];
		}

		// OBJECT item
		$targetId = $item->getTargetId();
		if (null === $targetId || !isset($targetsById[$targetId])) {
			return null;
		}
		$target = $targetsById[$targetId];

		if (!$this->isTargetAccessible($target, $site, $renderSiteId, $user, $publicOnly, $at, $isPersonalized)) {
			return null;
		}

		$tags[$cacheTagFactory->object($targetId)] = true;

		if ($target instanceof Page) {
			$path = trim($target->getPagePath() ?? $target->getSlug() ?? '', '/');
			$url = '' !== $path ? '/'.$path : '/';
			$label = (null !== $explicitLabel && '' !== $explicitLabel) ? $explicitLabel : $target->getTitle($locale);

			return ['label' => $label, 'url' => $url, 'targetId' => $targetId, 'targetType' => 'page'];
		}

		if ($target instanceof CustomContentEntry) {
			$path = trim($target->getPath() ?? $target->getSlug() ?? '', '/');
			if ('' === $path) {
				return null;
			}
			$label = (null !== $explicitLabel && '' !== $explicitLabel) ? $explicitLabel : $target->getTitle();

			return ['label' => $label, 'url' => '/'.$path, 'targetId' => $targetId, 'targetType' => 'customcontententry'];
		}

		if ($target instanceof TaxonomyTerm) {
			$taxId = $target->getTaxonomyId();
			$taxonomy = $taxId > 0 ? ($targetsById[$taxId] ?? $this->entityManager->find(Taxonomy::class, $taxId)) : null;
			if ($taxId > 0) {
				$tags[$cacheTagFactory->object($taxId)] = true;
			}
			$taxSlug = $taxonomy instanceof Taxonomy ? (string) $taxonomy->getSlug() : 'taxonomy';
			$pattern = is_string($item->getOptions()['urlPattern'] ?? null) ?
				$item->getOptions()['urlPattern'] :
				NavigationUrlValidator::DEFAULT_TAXONOMY_URL_PATTERN;
			try {
				$url = $this->urlValidator->renderTaxonomyTermUrl(
					$pattern,
					$taxSlug,
					$target->getSlug() ?? '',
					$target->getTermPath() ?? $target->getSlug() ?? '',
				);
			} catch (\InvalidArgumentException) {
				return null;
			}
			$label = (null !== $explicitLabel && '' !== $explicitLabel) ? $explicitLabel : $target->getName();

			return ['label' => $label, 'url' => $url, 'targetId' => $targetId, 'targetType' => 'taxonomyterm'];
		}

		return null;
	}

	/**
	 * @param array<int, DbObject>   $targetsById
	 * @param array<int, list<Page>> $sitePagesCache
	 * @param array<string, true>    $tags
	 *
	 * @return list<ResolvedNavigationMenuItem>
	 */
	private function expandPageTree(
		NavigationMenuItem $item,
		array $targetsById,
		?Site $site,
		int $renderSiteId,
		?string $locale,
		?User $user,
		bool $publicOnly,
		?\DateTimeImmutable $at,
		?string $currentPath,
		?string $rawCurrentPath,
		int $currentDepth,
		int $menuMaxDepth,
		int &$nodeBudget,
		int &$candidateBudget,
		array &$sitePagesCache,
		array &$tags,
		CacheTag $cacheTagFactory,
		bool &$isPersonalized,
	): array {
		if (null === $this->pages || $renderSiteId <= 0) {
			return [];
		}

		$tags[$cacheTagFactory->listing($renderSiteId, 'page')] = true;
		$options = $item->getOptions();
		$localMaxDepth = max(1, min(NavigationMenuService::MAX_DYNAMIC_DEPTH, (int) ($options['maxDepth'] ?? 2)));
		$effectiveMaxDepth = min($menuMaxDepth, $currentDepth + $localMaxDepth - 1);
		$localBudget = min($nodeBudget, max(1, min(NavigationMenuService::MAX_DYNAMIC_ITEMS, (int) ($options['maxItems'] ?? 50))));

		// If a root targetId is specified, verify the root page itself is accessible even when includeRoot is false.
		$targetId = $item->getTargetId();
		if (null !== $targetId && $targetId > 0) {
			$rootPage = $targetsById[$targetId] ?? null;
			if (!$rootPage instanceof Page || !$this->isTargetAccessible($rootPage, $site, $renderSiteId, $user, $publicOnly, $at, $isPersonalized)) {
				return [];
			}
		}

		if (!isset($sitePagesCache[$renderSiteId])) {
			$qb = $this->pages->createQueryBuilder('p', null, ['filterBySite' => false, 'filterByPublished' => false])->
				leftJoin('p.properties', 'props', 'WITH', 'props.name IN (:navProps)')->
				addSelect('props')->
				where('p.site = :siteId')->
				setParameter('siteId', $renderSiteId)->
				setParameter('navProps', ['title', 'slug', 'settings']);
			if ($publicOnly || null === $user) {
				$qb->andWhere('p.isPublished = true');
			}
			/** @var list<Page> $fetched */
			$fetched = $qb->orderBy('p.position', \SortDirection::Ascending)->
				addOrderBy('p.id', \SortDirection::Ascending)->
				getQuery()->
				getResult();
			$sitePagesCache[$renderSiteId] = $fetched;
		}
		$allPages = $sitePagesCache[$renderSiteId];

		/** @var array<int, list<Page>> $byParent */
		$byParent = [];
		/** @var list<Page> $rootPages */
		$rootPages = [];
		foreach ($allPages as $page) {
			$pid = $page->getParentId();
			if (null === $pid) {
				$rootPages[] = $page;
			} else {
				$byParent[$pid][] = $page;
			}
		}

		$startPages = null !== $targetId && $targetId > 0 ? ($byParent[$targetId] ?? []) : $rootPages;
		$includeRoot = (bool) ($options['includeRoot'] ?? false);
		if ($includeRoot && null !== $targetId && isset($targetsById[$targetId]) && $targetsById[$targetId] instanceof Page) {
			$startPages = [$targetsById[$targetId]];
		}

		$itemPrefix = 'page_tree_'.(int) $item->getId().'_';

		return $this->buildDynamicPageBranch(
			pages: $startPages,
			byParent: $byParent,
			site: $site,
			renderSiteId: $renderSiteId,
			locale: $locale,
			user: $user,
			publicOnly: $publicOnly,
			at: $at,
			currentPath: $currentPath,
			rawCurrentPath: $rawCurrentPath,
			depth: $currentDepth,
			maxDepth: $effectiveMaxDepth,
			localBudget: $localBudget,
			globalBudget: $nodeBudget,
			candidateBudget: $candidateBudget,
			tags: $tags,
			cacheTagFactory: $cacheTagFactory,
			isPersonalized: $isPersonalized,
			idPrefix: $itemPrefix,
			visited: [],
		);
	}

	/**
	 * @param list<Page>            $pages
	 * @param array<int,list<Page>> $byParent
	 * @param array<string, true>   $tags
	 * @param array<int, true>      $visited
	 *
	 * @return list<ResolvedNavigationMenuItem>
	 */
	private function buildDynamicPageBranch(
		array $pages,
		array $byParent,
		?Site $site,
		int $renderSiteId,
		?string $locale,
		?User $user,
		bool $publicOnly,
		?\DateTimeImmutable $at,
		?string $currentPath,
		?string $rawCurrentPath,
		int $depth,
		int $maxDepth,
		int &$localBudget,
		int &$globalBudget,
		int &$candidateBudget,
		array &$tags,
		CacheTag $cacheTagFactory,
		bool &$isPersonalized,
		string $idPrefix,
		array $visited,
	): array {
		if ($depth > $maxDepth || $localBudget <= 0 || $globalBudget <= 0 || $candidateBudget <= 0) {
			return [];
		}

		$result = [];
		foreach ($pages as $page) {
			if ($localBudget <= 0 || $globalBudget <= 0 || $candidateBudget <= 0) {
				break;
			}
			--$candidateBudget;
			$pageId = (int) ($page->getId() ?? 0);
			if ($pageId <= 0 || isset($visited[$pageId])) {
				continue;
			}
			$visited[$pageId] = true;

			if (!$this->isTargetAccessible($page, $site, $renderSiteId, $user, $publicOnly, $at, $isPersonalized)) {
				continue;
			}

			--$localBudget;
			--$globalBudget;
			$tags[$cacheTagFactory->object($pageId)] = true;

			$path = trim($page->getPagePath() ?? $page->getSlug() ?? '', '/');
			$url = '' !== $path ? '/'.$path : '/';
			$children = $depth < $maxDepth && isset($byParent[$pageId]) ?
				$this->buildDynamicPageBranch(
					pages: $byParent[$pageId],
					byParent: $byParent,
					site: $site,
					renderSiteId: $renderSiteId,
					locale: $locale,
					user: $user,
					publicOnly: $publicOnly,
					at: $at,
					currentPath: $currentPath,
					rawCurrentPath: $rawCurrentPath,
					depth: $depth + 1,
					maxDepth: $maxDepth,
					localBudget: $localBudget,
					globalBudget: $globalBudget,
					candidateBudget: $candidateBudget,
					tags: $tags,
					cacheTagFactory: $cacheTagFactory,
					isPersonalized: $isPersonalized,
					idPrefix: $idPrefix,
					visited: $visited,
				) :
				[];

			$isActive = null !== $currentPath && $this->isExactPathMatch($url, $currentPath, $rawCurrentPath);
			$isActiveTrail = $isActive || $this->anyChildActive($children);

			$result[] = new ResolvedNavigationMenuItem(
				id: $idPrefix.$pageId,
				type: NavigationMenuItemType::OBJECT->value,
				label: $page->getTitle($locale),
				url: $url,
				targetId: $pageId,
				targetType: 'page',
				active: $isActive,
				activeTrail: $isActiveTrail,
				children: $children,
			);
		}

		return $result;
	}

	/**
	 * @param array<int, DbObject> $targetsById
	 * @param array<string, true>  $tags
	 *
	 * @return list<ResolvedNavigationMenuItem>
	 */
	private function expandTaxonomyTerms(
		NavigationMenuItem $item,
		array $targetsById,
		?Site $site,
		int $renderSiteId,
		?User $user,
		bool $publicOnly,
		?\DateTimeImmutable $at,
		?string $currentPath,
		?string $rawCurrentPath,
		int $currentDepth,
		int $menuMaxDepth,
		int &$nodeBudget,
		array &$tags,
		CacheTag $cacheTagFactory,
		bool &$isPersonalized,
	): array {
		$taxId = $item->getTargetId();
		if (null === $this->taxonomyTerms || null === $taxId || !isset($targetsById[$taxId])) {
			return [];
		}
		$taxonomy = $targetsById[$taxId];
		if (!$taxonomy instanceof Taxonomy) {
			return [];
		}
		if (!$this->isTargetAccessible($taxonomy, $site, $renderSiteId, $user, $publicOnly, $at, $isPersonalized)) {
			return [];
		}
		$taxSiteId = (int) $taxonomy->getSiteId();

		$tags[$cacheTagFactory->object($taxId)] = true;
		if ($renderSiteId > 0) {
			$tags[$cacheTagFactory->listing($renderSiteId, 'term')] = true;
		}

		$options = $item->getOptions();
		$localMaxDepth = max(1, min(NavigationMenuService::MAX_DYNAMIC_DEPTH, (int) ($options['maxDepth'] ?? 2)));
		$effectiveMaxDepth = min($menuMaxDepth, $currentDepth + $localMaxDepth - 1);
		$localBudget = min($nodeBudget, max(1, min(NavigationMenuService::MAX_DYNAMIC_ITEMS, (int) ($options['maxItems'] ?? 50))));
		$pattern = is_string($options['urlPattern'] ?? null) ?
			$options['urlPattern'] :
			NavigationUrlValidator::DEFAULT_TAXONOMY_URL_PATTERN;

		$terms = $this->taxonomyTerms->findByTaxonomy($taxId, $taxSiteId);
		/** @var array<int, list<TaxonomyTerm>> $byParent */
		$byParent = [];
		/** @var list<TaxonomyTerm> $rootTerms */
		$rootTerms = [];
		foreach ($terms as $term) {
			$pid = $term->getParentId();
			if (null === $pid) {
				$rootTerms[] = $term;
			} else {
				$byParent[$pid][] = $term;
			}
		}

		return $this->buildDynamicTermBranch(
			terms: $rootTerms,
			byParent: $byParent,
			taxonomySlug: $taxonomy->getSlug() ?? '',
			pattern: $pattern,
			currentPath: $currentPath,
			rawCurrentPath: $rawCurrentPath,
			depth: $currentDepth,
			maxDepth: $effectiveMaxDepth,
			localBudget: $localBudget,
			globalBudget: $nodeBudget,
			tags: $tags,
			cacheTagFactory: $cacheTagFactory,
			idPrefix: 'tax_terms_'.(int) $item->getId().'_',
			visited: [],
		);
	}

	/**
	 * @param list<TaxonomyTerm>            $terms
	 * @param array<int,list<TaxonomyTerm>> $byParent
	 * @param array<string, true>           $tags
	 * @param array<int, true>              $visited
	 *
	 * @return list<ResolvedNavigationMenuItem>
	 */
	private function buildDynamicTermBranch(
		array $terms,
		array $byParent,
		string $taxonomySlug,
		string $pattern,
		?string $currentPath,
		?string $rawCurrentPath,
		int $depth,
		int $maxDepth,
		int &$localBudget,
		int &$globalBudget,
		array &$tags,
		CacheTag $cacheTagFactory,
		string $idPrefix,
		array $visited,
	): array {
		if ($depth > $maxDepth || $localBudget <= 0 || $globalBudget <= 0) {
			return [];
		}

		$result = [];
		foreach ($terms as $term) {
			if ($localBudget <= 0 || $globalBudget <= 0) {
				break;
			}
			$termId = (int) ($term->getId() ?? 0);
			if ($termId <= 0 || isset($visited[$termId])) {
				continue;
			}
			$visited[$termId] = true;

			try {
				$url = $this->urlValidator->renderTaxonomyTermUrl(
					$pattern,
					$taxonomySlug,
					$term->getSlug() ?? '',
					$term->getTermPath() ?? $term->getSlug() ?? '',
				);
			} catch (\InvalidArgumentException) {
				continue;
			}

			--$localBudget;
			--$globalBudget;
			$tags[$cacheTagFactory->object($termId)] = true;

			$children = $depth < $maxDepth && isset($byParent[$termId]) ?
				$this->buildDynamicTermBranch(
					terms: $byParent[$termId],
					byParent: $byParent,
					taxonomySlug: $taxonomySlug,
					pattern: $pattern,
					currentPath: $currentPath,
					rawCurrentPath: $rawCurrentPath,
					depth: $depth + 1,
					maxDepth: $maxDepth,
					localBudget: $localBudget,
					globalBudget: $globalBudget,
					tags: $tags,
					cacheTagFactory: $cacheTagFactory,
					idPrefix: $idPrefix,
					visited: $visited,
				) :
				[];

			$isActive = null !== $currentPath && $this->isExactPathMatch($url, $currentPath, $rawCurrentPath);
			$isActiveTrail = $isActive || $this->anyChildActive($children);

			$result[] = new ResolvedNavigationMenuItem(
				id: $idPrefix.$termId,
				type: NavigationMenuItemType::OBJECT->value,
				label: $term->getName(),
				url: $url,
				targetId: $termId,
				targetType: 'taxonomyterm',
				active: $isActive,
				activeTrail: $isActiveTrail,
				children: $children,
			);
		}

		return $result;
	}

	private function isTargetAccessible(
		DbObject $target,
		?Site $site,
		int $renderSiteId,
		?User $user,
		bool $publicOnly,
		?\DateTimeImmutable $at,
		bool &$isPersonalized,
	): bool {
		// Defense-in-depth tenant isolation at resolution time.
		$targetSiteId = (int) $target->getSiteId();
		$isGlobalTaxonomyTarget = ($target instanceof Taxonomy || $target instanceof TaxonomyTerm) && 0 === $targetSiteId;
		if ($renderSiteId > 0 && $targetSiteId !== $renderSiteId && !$isGlobalTaxonomyTarget) {
			return false;
		}

		if ($publicOnly || null === $user) {
			if (!$this->accessGuard->isPublishedAt($target, $at)) {
				return false;
			}
			if (null !== $this->sectionAccessEvaluator && !$this->sectionAccessEvaluator->isPubliclyAccessible($target, $site)) {
				return false;
			}

			return true;
		}

		// Authenticated web context: flag personalized if target is unpublished or non-publicly accessible
		// so RenderedFragmentCache (e.g. user_group scope) never leaks drafts/restricted items.
		if (
			!$this->accessGuard->isPublishedAt($target, $at) ||
			(null !== $this->sectionAccessEvaluator && !$this->sectionAccessEvaluator->isPubliclyAccessible($target, $site))
		) {
			$isPersonalized = true;
		}

		return $this->accessGuard->canView($user, $target, $site, $at);
	}

	private function resolveLocalizedStringProperty(DbObject $object, string $propertyName, ?LocaleTag $localeTag): ?string
	{
		$property = $object->getProperties()->get($propertyName);
		if (null === $property || $property->isSecret()) {
			return null;
		}

		if (null !== $property->getLocalizedValue() && null !== $this->localizedProperties) {
			$resolved = $this->localizedProperties->resolve($object, $property, $localeTag);
			if (is_string($resolved?->value) && '' !== trim($resolved->value)) {
				return trim($resolved->value);
			}
		}

		$raw = $property->getValue();
		if (is_string($raw)) {
			return '' !== trim($raw) ? trim($raw) : null;
		}
		if (is_array($raw)) {
			$translations = is_array($raw['translations'] ?? null) ? $raw['translations'] : $raw;
			if (null !== $localeTag && is_string($translations[$localeTag->getTag()] ?? null) && '' !== trim($translations[$localeTag->getTag()])) {
				return trim($translations[$localeTag->getTag()]);
			}
			foreach ($translations as $val) {
				if (is_string($val) && '' !== trim($val)) {
					return trim($val);
				}
			}
		}

		return null;
	}

	private function normalizePath(string $path): string
	{
		$uri = Uri::parse($path);
		$clean = null !== $uri ? trim($uri->getPath()) : trim($path);
		if ('' === $clean || '/' === $clean) {
			return '/';
		}

		return '/'.trim($clean, '/');
	}

	private function isExactPathMatch(string $url, string $normalizedCurrentPath, ?string $rawCurrentPath = null): bool
	{
		if (!str_starts_with($url, '/')) {
			return false;
		}
		if ($this->normalizePath($url) !== $normalizedCurrentPath) {
			return false;
		}

		$itemQuery = Uri::parse($url)?->getQuery();
		if (is_string($itemQuery) && '' !== $itemQuery) {
			$currentQuery = null !== $rawCurrentPath ? Uri::parse($rawCurrentPath)?->getQuery() : null;
			if (!is_string($currentQuery) || '' === $currentQuery) {
				return false;
			}
			parse_str($itemQuery, $itemParams);
			parse_str($currentQuery, $currentParams);
			ksort($itemParams);
			ksort($currentParams);

			return $itemParams === $currentParams;
		}

		return true;
	}

	/** @param list<ResolvedNavigationMenuItem> $children */
	private function anyChildActive(array $children): bool
	{
		return array_any($children, static fn (ResolvedNavigationMenuItem $child): bool => $child->active || $child->activeTrail);
	}

	private function buildRel(string $rel, bool $openInNewTab): string
	{
		$split = '' !== trim($rel) ? preg_split('/\s+/', trim($rel)) : [];
		$tokens = is_array($split) ? $split : [];
		if ($openInNewTab) {
			$tokens[] = 'noopener';
			$tokens[] = 'noreferrer';
		}

		return implode(' ', array_values(array_unique(array_filter($tokens, static fn (string $t): bool => '' !== $t))));
	}

	/** @param array<string, mixed> $overlay */
	private function resolveStagedOverlayMenu(
		int $menuId,
		string $slug,
		?string $location,
		array $overlay,
		?Site $site,
		bool $publicOnly,
		?User $user,
	): ResolvedNavigationMenu {
		$effectiveUser = $publicOnly ? null : $user;
		$payload = is_array($overlay['payload'] ?? null) ? $overlay['payload'] : [];
		$name = is_string($payload['name'] ?? null) && '' !== trim($payload['name']) ? trim($payload['name']) : $slug;
		$loc = is_string($payload['location'] ?? null) ? $payload['location'] : $location;

		if (($publicOnly || null === $effectiveUser) && IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return new ResolvedNavigationMenu(id: $menuId, slug: $slug, name: $name, location: $loc, items: [], cacheTags: [], isPersonalized: true);
		}
		if (ContentReleaseItem::OP_DELETE === ($overlay['operation'] ?? null)) {
			return new ResolvedNavigationMenu(id: $menuId, slug: $slug, name: $name, location: $loc, items: [], cacheTags: [], isPersonalized: false);
		}

		$items = [];
		$rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
		foreach ($rawItems as $idx => $raw) {
			if (!is_array($raw) || false === ($raw['enabled'] ?? true)) {
				continue;
			}
			$label = is_string($raw['label'] ?? null) ? $raw['label'] : '';
			$url = is_string($raw['url'] ?? null) ? $raw['url'] : '#';
			$items[] = new ResolvedNavigationMenuItem(
				id: is_numeric($raw['id'] ?? null) ? (string) (int) $raw['id'] : (string) ($idx + 1),
				type: is_string($raw['itemType'] ?? null) ? $raw['itemType'] : NavigationMenuItemType::CUSTOM_URL->value,
				label: $label,
				url: $url,
				openInNewTab: false,
				rel: '',
				cssClass: '',
				icon: null,
				active: false,
				activeTrail: false,
				children: [],
			);
		}

		return new ResolvedNavigationMenu(id: $menuId, slug: $slug, name: $name, location: $loc, items: $items, cacheTags: [], isPersonalized: false);
	}
}
