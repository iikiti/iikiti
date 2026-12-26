<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Search\Entity\SearchMerchandisingTarget;

/**
 * @extends ServiceEntityRepository<SearchMerchandisingTarget>
 */
class SearchMerchandisingTargetRepository extends ServiceEntityRepository
{
	public function __construct(
		ManagerRegistry $registry,
		string $entityClass = SearchMerchandisingTarget::class,
	) {
		parent::__construct($registry, $entityClass);
	}
}
