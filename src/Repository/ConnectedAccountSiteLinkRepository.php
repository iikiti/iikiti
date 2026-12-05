<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;

/**
 * @extends ServiceEntityRepository<ConnectedAccountSiteLink>
 */
class ConnectedAccountSiteLinkRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ConnectedAccountSiteLink::class);
	}

	/** @return list<ConnectedAccountSiteLink> */
	public function findByAccount(int $accountId): array
	{
		/** @var list<ConnectedAccountSiteLink> $rows */
		$rows = $this->findBy(['accountId' => $accountId], ['siteId' => 'ASC', 'id' => 'ASC']);

		return $rows;
	}

	/** @return list<ConnectedAccountSiteLink> */
	public function findBySite(int $siteId): array
	{
		/** @var list<ConnectedAccountSiteLink> $rows */
		$rows = $this->findBy(['siteId' => $siteId], ['id' => 'ASC']);

		return $rows;
	}

	/** @return list<ConnectedAccountSiteLink> */
	public function findEnabledForSite(int $siteId, bool $headTagOnly = false): array
	{
		$criteria = ['siteId' => $siteId, 'enabled' => true];
		if ($headTagOnly) {
			$criteria['injectHeadTag'] = true;
		}

		/** @var list<ConnectedAccountSiteLink> $rows */
		$rows = $this->findBy($criteria, ['id' => 'ASC']);

		return $rows;
	}
}
