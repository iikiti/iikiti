<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Routing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Repository\Object\PageRepository;

/**
 * Resolves normalized multi-segment public URL paths (`/{path}`) for the
 * current site using `page_route_paths` and `custom_content_route_paths`,
 * falling back to legacy single-segment slugs.
 */
final readonly class PublicContentRouteResolver
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PageRepository $pages,
		private ReservedRoutePrefixRegistry $reservedPrefixes,
		private DatabaseTableNameResolver $tableNames,
		private ?CustomContentEntryRepository $customEntries = null,
	) {
	}

	public function resolve(string $rawPath): ?DbObject
	{
		$path = strtolower(trim($rawPath, " \t\n\r\0\x0B/"));
		if ('' === $path || $this->reservedPrefixes->isReserved($path)) {
			return null;
		}

		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$conn = $this->entityManager->getConnection();

		if ($siteId > 0) {
			$pageId = $conn->fetchOne(
				$this->tableNames->qualifySql('SELECT page_id FROM page_route_paths WHERE site_id = :siteId AND path = :path LIMIT 1'),
				['siteId' => $siteId, 'path' => $path],
			);
			if (false !== $pageId && is_numeric($pageId)) {
				$page = $this->pages->find((int) $pageId);
				if ($page instanceof Page) {
					return $page;
				}
			}

			if (null !== $this->customEntries) {
				$entryId = $conn->fetchOne(
					$this->tableNames->qualifySql('SELECT entry_id FROM custom_content_route_paths WHERE site_id = :siteId AND path = :path LIMIT 1'),
					['siteId' => $siteId, 'path' => $path],
				);
				if (false !== $entryId && is_numeric($entryId)) {
					$entry = $this->customEntries->find((int) $entryId);
					if ($entry instanceof CustomContentEntry) {
						return $entry;
					}
				}
			}
		}

		if (!str_contains($path, '/')) {
			$candidates = $this->pages->findByProperty('slug', $path, ['limit' => 1]);
			$legacy = $candidates[0] ?? null;
			if ($legacy instanceof Page && null === $legacy->getParentId() && null === $legacy->getPagePath()) {
				return $legacy;
			}
		}

		return null;
	}
}
