<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\PageRepository;

/**
 * Resolves hierarchical breadcrumb trails for both `BreadcrumbList` JSON-LD
 * and the `breadcrumbs` Block Editor widget.
 */
final readonly class BreadcrumbTrailResolver
{
	private const MAX_DEPTH = 10;

	public function __construct(
		private ?PageRepository $pages = null,
	) {
	}

	/**
	 * @param array<string, mixed> $breadcrumbSettings
	 *
	 * @return list<array{label:string,url:string,isCurrent:bool}>
	 */
	public function resolve(
		?Site $site,
		?DbObject $object,
		string $siteRoot,
		string $siteName,
		string $pageTitle,
		string $canonicalUrl,
		array $breadcrumbSettings = [],
		?string $overrideTitle = null,
	): array {
		$homeLabel = is_string($breadcrumbSettings['homeLabel'] ?? null) && '' !== trim($breadcrumbSettings['homeLabel'])
			? trim($breadcrumbSettings['homeLabel'])
			: $siteName;

		$items = [
			['label' => $homeLabel, 'url' => $siteRoot, 'isCurrent' => $canonicalUrl === $siteRoot],
		];

		if ($canonicalUrl === $siteRoot) {
			return $items;
		}

		if ($object instanceof Page && null !== $this->pages) {
			$ancestors = [];
			$visited = [];
			if (null !== $object->getId()) {
				$visited[(int) $object->getId()] = true;
			}
			$parentId = $object->getParentId();
			$depth = 0;

			while (null !== $parentId && $parentId > 0 && $depth < self::MAX_DEPTH && !isset($visited[$parentId])) {
				$visited[$parentId] = true;
				$parent = $this->pages->find($parentId);
				if (!$parent instanceof Page) {
					break;
				}
				if (null !== $site && null !== $site->getId() && (int) $parent->getSiteId() !== (int) $site->getId()) {
					break;
				}
				$path = $parent->getPagePath() ?? $parent->getSlug();
				$parentUrl = is_string($path) && '' !== trim($path)
					? rtrim($siteRoot, '/').'/'.ltrim(trim($path), '/')
					: $siteRoot;
				$parentTitle = trim($parent->getTitle());
				if ('' === $parentTitle) {
					$parentTitle = is_string($path) ? $path : 'Page';
				}
				$ancestors[] = ['label' => $parentTitle, 'url' => $parentUrl, 'isCurrent' => false];
				$parentId = $parent->getParentId();
				++$depth;
			}

			foreach (array_reverse($ancestors) as $ancestor) {
				$items[] = $ancestor;
			}
		} elseif ($object instanceof CustomContentEntry) {
			$slug = $object->getContentTypeSlug();
			if ('' !== $slug) {
				$items[] = [
					'label' => ucwords(str_replace(['_', '-'], ' ', $slug)),
					'url' => rtrim($siteRoot, '/').'/'.ltrim($slug, '/'),
					'isCurrent' => false,
				];
			}
		}

		$currentLabel = null !== $overrideTitle && '' !== trim($overrideTitle) ? trim($overrideTitle) : $pageTitle;
		if ('' !== trim($currentLabel)) {
			$items[] = [
				'label' => $currentLabel,
				'url' => $canonicalUrl,
				'isCurrent' => true,
			];
		}

		return $items;
	}
}
