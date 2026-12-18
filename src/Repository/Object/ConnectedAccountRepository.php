<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @extends ObjectRepository<ConnectedAccount>
 */
class ConnectedAccountRepository extends ObjectRepository
{
	public function __construct(ManagerRegistry $registry, SiteRegistry $siteRegistry, DatabaseCacheManager $cacheManager)
	{
		parent::__construct($registry, $siteRegistry, $cacheManager, ConnectedAccount::class);
	}

	/**
	 * @return list<ConnectedAccount>
	 */
	public function findAllGlobal(?string $provider = null): array
	{
		$qb = $this->createQueryBuilder('ca')->
			andWhere('ca.site = :siteId')->
			setParameter('siteId', 0)->
			orderBy('ca.created_date', \SortDirection::Descending);

		if (null !== $provider && '' !== trim($provider)) {
			$qb->andWhere('ca.provider = :provider')->
				setParameter('provider', trim($provider));
		}

		/** @var list<ConnectedAccount> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}

	public function findOneByProviderAndExternalId(string $provider, string $externalId): ?ConnectedAccount
	{
		$row = $this->createQueryBuilder('ca')->
			andWhere('ca.site = :siteId')->
			andWhere('ca.provider = :provider')->
			andWhere('ca.externalId = :externalId')->
			setParameter('siteId', 0)->
			setParameter('provider', trim($provider))->
			setParameter('externalId', trim($externalId))->
			setMaxResults(1)->
			getQuery()->
			getOneOrNullResult();

		return $row instanceof ConnectedAccount ? $row : null;
	}
}
