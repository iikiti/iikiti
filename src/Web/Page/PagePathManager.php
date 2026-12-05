<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Page;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Event\PagePathsChangedEvent;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Security\SectionAccessManager;
use iikiti\CMS\Web\Routing\ReservedRoutePrefixRegistry;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Maintains hierarchical `page_path` values, parent/cycle/depth invariants
 * (`MAX_DEPTH = 12`), `page_route_paths` uniqueness, and cascading updates to
 * descendants on rename or reparent.
 */
final readonly class PagePathManager
{
	public const MAX_DEPTH = 12;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private PageRepository $pages,
		private ReservedRoutePrefixRegistry $reservedPrefixes,
		private DatabaseTableNameResolver $tableNames,
		private ?EventDispatcherInterface $eventDispatcher = null,
		private ?SectionAccessManager $sectionAccessManager = null,
	) {
	}

	public function validateSlugSegment(string $slug): string
	{
		$clean = strtolower(trim($slug, " \t\n\r\0\x0B/"));
		if ('' === $clean || 1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,127}$/', $clean)) {
			throw new \InvalidArgumentException('Slug must be 1–128 characters (lowercase letters, digits, hyphens, underscores).');
		}

		return $clean;
	}

	public function assertValidParent(?Page $page, ?Page $parent, int $siteId): int
	{
		if (null === $parent) {
			return 1;
		}
		if ((int) $parent->getSiteId() !== $siteId) {
			throw new \InvalidArgumentException('Parent page belongs to a different site.');
		}

		$pageId = $page?->getId();
		$depth = 1;
		$cursor = $parent;
		$visited = [];
		while (null !== $cursor) {
			$cid = (int) ($cursor->getId() ?? 0);
			if (null !== $pageId && $cid === (int) $pageId) {
				throw new \InvalidArgumentException('A page cannot be moved under itself or one of its descendants.');
			}
			if (isset($visited[$cid])) {
				throw new \InvalidArgumentException('Cycle detected in page hierarchy.');
			}
			$visited[$cid] = true;
			++$depth;
			if ($depth > self::MAX_DEPTH) {
				throw new \InvalidArgumentException(sprintf('Page hierarchy depth cannot exceed %d levels.', self::MAX_DEPTH));
			}
			$pid = $cursor->getParentId();
			$cursor = null !== $pid ? $this->pages->find($pid, null, null, ['filterBySite' => false, 'filterByPublished' => false]) : null;
		}

		return $depth;
	}

	public function syncPageAndDescendants(Page $page, bool $emitEvents = true): void
	{
		$siteId = (int) $page->getSiteId();
		$slug = $this->validateSlugSegment($page->getSlug() ?? '');
		$parentId = $page->getParentId();
		$parent = null !== $parentId ?
			$this->pages->find($parentId, null, null, ['filterBySite' => false, 'filterByPublished' => false]) :
			null;
		if (null !== $parentId && !$parent instanceof Page) {
			throw new \InvalidArgumentException(sprintf('Parent page #%d not found.', $parentId));
		}

		$pageDepth = $this->assertValidParent($page, $parent, $siteId);

		$parentPath = $parent instanceof Page ? trim($parent->getPagePath() ?? $parent->getSlug() ?? '', '/') : '';
		$fullPath = '' !== $parentPath ? $parentPath.'/'.$slug : $slug;
		if (strlen($fullPath) > 512) {
			throw new \InvalidArgumentException('Page path cannot exceed 512 characters.');
		}

		if ($this->reservedPrefixes->isReserved($fullPath)) {
			throw new \InvalidArgumentException(sprintf('Path "%s" uses a reserved route prefix.', $fullPath));
		}

		/** @var list<array{pageId: int, oldPath: string, newPath: string}> $changes */
		$changes = [];

		$this->entityManager->getConnection()->transactional(function () use ($page, $slug, $fullPath, $siteId, $pageDepth, &$changes): void {
			$existingPageId = $page->getId();
			$oldPath = null !== $existingPageId ? $this->fetchPersistedRoutePath((int) $existingPageId, $page->getPagePath()) : null;

			$page->setProperty('slug', $slug);
			$page->setPagePath($fullPath);
			$this->entityManager->persist($page);
			$this->entityManager->flush();

			$pageId = (int) $page->getId();
			$this->upsertRoutePath($siteId, $pageId, $fullPath);
			if (null !== $oldPath && '' !== $oldPath && $oldPath !== $fullPath) {
				$changes[] = [
					'pageId' => $pageId,
					'oldPath' => $oldPath,
					'newPath' => $fullPath,
				];
			}

			$this->syncChildren($pageId, $fullPath, $siteId, $pageDepth + 1, $changes);
			$this->entityManager->flush();
		});

		$this->sectionAccessManager?->recomputeSubtreeForPage($page);

		if ($emitEvents && [] !== $changes) {
			$this->eventDispatcher?->dispatch(new PagePathsChangedEvent($siteId, $changes));
		}
	}

	public function rebuildAllForSite(?int $siteId = null): int
	{
		$criteria = null !== $siteId ? ['site' => $siteId] : [];
		/** @var list<Page> $all */
		$all = $this->pages->findBy($criteria, ['id' => 'ASC'], null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		$byId = [];
		foreach ($all as $p) {
			if (null !== $p->getId()) {
				$byId[(int) $p->getId()] = $p;
			}
		}
		$roots = array_filter($all, static fn (Page $p): bool => null === $p->getParentId() || !isset($byId[$p->getParentId()]));
		$count = 0;
		foreach ($roots as $root) {
			if (null !== $root->getParentId() && !isset($byId[$root->getParentId()])) {
				$root->setParentId(null);
			}
			if (null !== $root->getSlug()) {
				$this->syncPageAndDescendants($root, emitEvents: false);
				++$count;
			}
		}

		return $count;
	}

	/**
	 * @param list<array{pageId: int, oldPath: string, newPath: string}> $changes
	 */
	private function syncChildren(int $parentId, string $parentPath, int $siteId, int $depth, array &$changes): void
	{
		if ($depth > self::MAX_DEPTH) {
			throw new \InvalidArgumentException(sprintf('Page hierarchy depth cannot exceed %d levels.', self::MAX_DEPTH));
		}
		/** @var list<Page> $children */
		$children = $this->pages->findBy(
			['parentId' => $parentId, 'site' => $siteId],
			['position' => 'ASC', 'id' => 'ASC'],
			null,
			null,
			['filterBySite' => false, 'filterByPublished' => false],
		);

		foreach ($children as $child) {
			$slug = $this->validateSlugSegment($child->getSlug() ?? '');
			$childPath = $parentPath.'/'.$slug;
			if (strlen($childPath) > 512) {
				throw new \InvalidArgumentException('Descendant page path cannot exceed 512 characters.');
			}
			$childId = (int) $child->getId();
			$oldChildPath = $this->fetchPersistedRoutePath($childId, $child->getPagePath());
			$child->setPagePath($childPath);
			$this->entityManager->persist($child);
			$this->upsertRoutePath($siteId, $childId, $childPath);
			if (null !== $oldChildPath && '' !== $oldChildPath && $oldChildPath !== $childPath) {
				$changes[] = [
					'pageId' => $childId,
					'oldPath' => $oldChildPath,
					'newPath' => $childPath,
				];
			}
			$this->syncChildren($childId, $childPath, $siteId, $depth + 1, $changes);
		}
	}

	private function fetchPersistedRoutePath(int $pageId, ?string $fallbackPagePath): ?string
	{
		$existing = $this->entityManager->getConnection()->fetchOne(
			$this->tableNames->qualifySql('SELECT path FROM page_route_paths WHERE page_id = :pageId LIMIT 1'),
			['pageId' => $pageId],
		);
		if (is_string($existing) && '' !== trim($existing, '/')) {
			return trim($existing, '/');
		}
		if (null !== $fallbackPagePath && '' !== trim($fallbackPagePath, '/')) {
			return trim($fallbackPagePath, '/');
		}

		return null;
	}

	private function upsertRoutePath(int $siteId, int $pageId, string $path): void
	{
		$conn = $this->entityManager->getConnection();
		$customCollision = $conn->fetchOne(
			$this->tableNames->qualifySql('SELECT 1 FROM custom_content_route_paths WHERE site_id = :siteId AND path = :path LIMIT 1'),
			['siteId' => $siteId, 'path' => $path],
		);
		if (false !== $customCollision) {
			throw new \DomainException(sprintf('Path "%s" conflicts with an existing custom content entry.', $path), 409);
		}
		try {
			$conn->executeStatement(
				$this->tableNames->qualifySql('INSERT INTO page_route_paths (site_id, page_id, path) VALUES (:siteId, :pageId, :path) '.
				'ON CONFLICT (page_id) DO UPDATE SET site_id = EXCLUDED.site_id, path = EXCLUDED.path'),
				['siteId' => $siteId, 'pageId' => $pageId, 'path' => $path],
			);
		} catch (UniqueConstraintViolationException $exception) {
			throw new \DomainException(sprintf('Another page on this site already uses path "%s".', $path), 409, $exception);
		}
	}
}
