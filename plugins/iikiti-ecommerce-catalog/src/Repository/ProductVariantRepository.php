<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;

/**
 * @extends ServiceEntityRepository<ProductVariant>
 */
final class ProductVariantRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ProductVariant::class);
	}

	public function findBySiteAndSku(int $siteId, string $sku): ?ProductVariant
	{
		return $this->findOneBy(['siteId' => $siteId, 'sku' => strtoupper(trim($sku))]);
	}

	/**
	 * @return list<ProductVariant>
	 */
	public function findForProduct(int $siteId, int $productId): array
	{
		return $this->findBy(['siteId' => $siteId, 'productId' => $productId], ['position' => 'ASC', 'id' => 'ASC']);
	}
}
