<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\ConsentManagement\Entity\ConsentServiceDefinition;

/**
 * @extends ServiceEntityRepository<ConsentServiceDefinition>
 */
class ConsentServiceDefinitionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ConsentServiceDefinition::class);
	}

	/**
	 * Loads global + group service definitions, merges by serviceKey so group
	 * overrides (including `enabled = false`) take precedence, and returns only
	 * enabled services.
	 *
	 * @return list<ConsentServiceDefinition>
	 */
	public function findEnabledForGroup(?int $consentGroupId): array
	{
		$qb = $this->createQueryBuilder('s')->orderBy('s.name', \SortDirection::Ascending);
		if (null !== $consentGroupId && $consentGroupId > 0) {
			$qb->andWhere('s.consentGroupId IS NULL OR s.consentGroupId = :groupId')->
				setParameter('groupId', $consentGroupId);
		} else {
			$qb->andWhere('s.consentGroupId IS NULL');
		}

		/** @var list<ConsentServiceDefinition> $all */
		$all = $qb->getQuery()->getResult();

		$merged = [];
		// Apply global rows first
		foreach ($all as $row) {
			if (null === $row->getConsentGroupId()) {
				$merged[$row->getServiceKey()] = $row;
			}
		}
		// Group-specific rows override global rows (including enabled=false)
		foreach ($all as $row) {
			if (null !== $row->getConsentGroupId()) {
				$merged[$row->getServiceKey()] = $row;
			}
		}

		return array_values(array_filter($merged, static fn (ConsentServiceDefinition $s): bool => $s->isEnabled()));
	}
}
