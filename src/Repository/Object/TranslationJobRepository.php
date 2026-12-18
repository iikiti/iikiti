<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\TranslationJob;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<TranslationJob>
 */
class TranslationJobRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = TranslationJob::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	public function findOpenJob(int $siteId, string $sourceType, int $sourceId, string $targetLocale): ?TranslationJob
	{
		/** @var TranslationJob|null $job */
		$job = $this->createQueryBuilder('j', null, ['filterBySite' => false])->
			where('j.site = :siteId')->
			andWhere('j.sourceObjectType = :sourceType')->
			andWhere('j.sourceObjectId = :sourceId')->
			andWhere('j.targetLocale = :targetLocale')->
			andWhere('j.status IN (:openStatuses)')->
			setParameter('siteId', $siteId)->
			setParameter('sourceType', $sourceType)->
			setParameter('sourceId', $sourceId)->
			setParameter('targetLocale', $targetLocale)->
			setParameter('openStatuses', TranslationJob::OPEN_STATUSES)->
			orderBy('j.id', \SortDirection::Descending)->
			setMaxResults(1)->
			getQuery()->
			getOneOrNullResult();

		return $job;
	}

	/**
	 * @return list<TranslationJob>
	 */
	public function findForSite(
		int $siteId,
		?string $status = null,
		?string $targetLocale = null,
		int $limit = 100,
		int $offset = 0,
	): array {
		$qb = $this->createQueryBuilder('j', null, ['filterBySite' => false])->
			where('j.site = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('j.created_date', \SortDirection::Descending)->
			addOrderBy('j.id', \SortDirection::Descending)->
			setFirstResult(max(0, $offset))->
			setMaxResults(max(1, min(200, $limit)));

		if (null !== $status && '' !== $status) {
			$qb->andWhere('j.status = :status')->setParameter('status', $status);
		}
		if (null !== $targetLocale && '' !== $targetLocale) {
			$qb->andWhere('j.targetLocale = :targetLocale')->setParameter('targetLocale', $targetLocale);
		}

		/** @var list<TranslationJob> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}
}
