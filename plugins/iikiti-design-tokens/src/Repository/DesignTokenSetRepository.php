<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;

/**
 * Repository for DesignTokenSet entities.
 *
 * @template-extends ObjectRepository<DesignTokenSet>
 */
class DesignTokenSetRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = DesignTokenSet::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/**
	 * Returns all DesignTokenSet entities (cached at bootstrap TTL, global scope).
	 *
	 * @return list<DesignTokenSet>
	 */
	public function findAllCached(): array
	{
		/** @var list<DesignTokenSet> $all */
		$all = $this->findBy([], ['id' => 'ASC'], null, null, [
			'filterBySite' => false,
			'cacheTTL' => $this->getBootstrapCacheTtl(),
		]);

		return array_values($all);
	}

	/**
	 * Returns all active DesignTokenSet entities.
	 *
	 * @return list<DesignTokenSet>
	 */
	public function findAllActive(): array
	{
		return array_values(array_filter(
			$this->findAllCached(),
			static fn (DesignTokenSet $set): bool => $set->isActive(),
		));
	}

	public function findByScope(string $scopeType, int $scopeId, bool $bypassCache = false): ?DesignTokenSet
	{
		$sets = $bypassCache ?
			array_values($this->findBy([], ['id' => 'ASC'], null, null, ['filterBySite' => false, 'useCache' => false])) :
			$this->findAllCached();

		foreach ($sets as $set) {
			if ($set->getScopeType() === $scopeType && $set->getScopeId() === $scopeId) {
				return $set;
			}
		}

		return null;
	}
}
