<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;

/**
 * Shared DQL loader that temporarily disables Doctrine `site_filter` inside
 * `try/finally` so cross-site granted DAM assets can reach `RelatedSiteScope`.
 */
final class UnscopedDbObjectLoader
{
	/**
	 * @param list<int> $ids
	 *
	 * @return list<DbObject>
	 */
	public static function loadMany(EntityManagerInterface $entityManager, array $ids): array
	{
		$uniqueIds = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
		if ([] === $uniqueIds) {
			return [];
		}

		$filters = $entityManager->getFilters();
		$wasEnabled = $filters->isEnabled('site_filter');
		if ($wasEnabled) {
			$filters->disable('site_filter');
		}
		try {
			/** @var list<DbObject> $objects */
			$objects = $entityManager
				->createQuery('SELECT o FROM '.DbObject::class.' o WHERE o.id IN (:ids)')
				->setParameter('ids', $uniqueIds)
				->getResult();

			return $objects;
		} finally {
			if ($wasEnabled && !$filters->isEnabled('site_filter')) {
				$filters->enable('site_filter');
			}
		}
	}

	public static function loadOne(EntityManagerInterface $entityManager, int $id): ?DbObject
	{
		if ($id <= 0) {
			return null;
		}
		$results = self::loadMany($entityManager, [$id]);

		return $results[0] ?? null;
	}
}
