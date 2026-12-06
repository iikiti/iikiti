<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\EcommerceCore\Entity\Currency;

/**
 * @extends ServiceEntityRepository<Currency>
 */
final class CurrencyRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, Currency::class);
	}

	/**
	 * @return list<Currency>
	 */
	public function findEnabledForSite(int $siteId): array
	{
		return $this->findBy(['siteId' => $siteId, 'enabled' => true], ['isDefault' => 'DESC', 'code' => 'ASC']);
	}

	public function findBySiteAndCode(int $siteId, string $code): ?Currency
	{
		return $this->findOneBy(['siteId' => $siteId, 'code' => strtoupper(trim($code))]);
	}
}
