<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;

/**
 * @extends ServiceEntityRepository<StoreSettings>
 */
final class StoreSettingsRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, StoreSettings::class);
	}

	public function findForSite(int $siteId): ?StoreSettings
	{
		return $this->findOneBy(['siteId' => $siteId]);
	}

	public function getOrCreateForSite(int $siteId): StoreSettings
	{
		$existing = $this->findForSite($siteId);
		if (null !== $existing) {
			return $existing;
		}

		$settings = new StoreSettings($siteId);
		$this->getEntityManager()->persist($settings);

		return $settings;
	}
}
