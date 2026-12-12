<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequest;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequestItem;

/**
 * @extends ServiceEntityRepository<DsarRequestItem>
 */
class DsarRequestItemRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, DsarRequestItem::class);
	}

	/**
	 * @return list<DsarRequestItem>
	 */
	public function findByRequest(DsarRequest $request): array
	{
		return $this->findBy(['request' => $request], ['id' => 'ASC']);
	}

	public function findOneByRequestAndKey(DsarRequest $request, string $contributorKey): ?DsarRequestItem
	{
		return $this->findOneBy(['request' => $request, 'contributorKey' => $contributorKey]);
	}
}
