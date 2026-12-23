<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\GeoRouting\Entity\GeoRoutingRule;

/**
 * @extends ServiceEntityRepository<GeoRoutingRule>
 */
class GeoRoutingRuleRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, GeoRoutingRule::class);
	}

	/**
	 * @return list<GeoRoutingRule>
	 */
	public function findEnabledForSite(int $siteId): array
	{
		/** @var list<GeoRoutingRule> $rows */
		$rows = $this->findBy(
			['siteId' => $siteId, 'enabled' => true],
			['priority' => 'ASC', 'id' => 'ASC'],
		);

		return $rows;
	}

	/**
	 * @return list<GeoRoutingRule>
	 */
	public function findAllForSite(int $siteId): array
	{
		/** @var list<GeoRoutingRule> $rows */
		$rows = $this->findBy(
			['siteId' => $siteId],
			['priority' => 'ASC', 'id' => 'ASC'],
		);

		return $rows;
	}

	public function findOneForSite(int $siteId, int $id): ?GeoRoutingRule
	{
		$rule = $this->findOneBy(['siteId' => $siteId, 'id' => $id]);

		return $rule instanceof GeoRoutingRule ? $rule : null;
	}
}
