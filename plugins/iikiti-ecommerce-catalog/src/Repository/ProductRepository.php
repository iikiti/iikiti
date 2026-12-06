<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\EcommerceCatalog\Entity\Product;

/**
 * @extends ObjectRepository<Product>
 */
final class ProductRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, Product::class);
	}

	public function findBySiteAndSlug(int $siteId, string $slug): ?Product
	{
		$result = $this->findOneBy(['site' => $siteId, 'slug' => strtolower(trim($slug))]);

		return $result instanceof Product ? $result : null;
	}
}
