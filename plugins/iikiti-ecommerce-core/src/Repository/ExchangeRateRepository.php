<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\EcommerceCore\Entity\ExchangeRate;

/**
 * @extends ServiceEntityRepository<ExchangeRate>
 */
final class ExchangeRateRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ExchangeRate::class);
	}

	public function findRate(int $siteId, string $baseCurrency, string $targetCurrency): ?ExchangeRate
	{
		return $this->findOneBy([
			'siteId' => $siteId,
			'baseCurrency' => strtoupper(trim($baseCurrency)),
			'targetCurrency' => strtoupper(trim($targetCurrency)),
		]);
	}

	/**
	 * @return list<ExchangeRate>
	 */
	public function findAllForSite(int $siteId): array
	{
		return $this->findBy(['siteId' => $siteId], ['baseCurrency' => 'ASC', 'targetCurrency' => 'ASC']);
	}
}
