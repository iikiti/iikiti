<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\StaticExportTarget;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<StaticExportTarget>
 *
 * @method StaticExportTarget|null find($id, $lockMode = null, $lockVersion = null, array<string,mixed> $options = [])
 * @method StaticExportTarget|null findOneBy(array<string,mixed> $criteria, ?array<string,mixed> $orderBy = null, array<string,mixed> $options = [])
 * @method StaticExportTarget[]    findAll(array<string,mixed> $options = [])
 * @method StaticExportTarget[]    findBy(array<string,mixed> $criteria, ?array<string,mixed> $orderBy = null, $limit = null, $offset = null, array<string,mixed> $options = [])
 */
class StaticExportTargetRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, StaticExportTarget::class);
	}

	/** @return list<StaticExportTarget> */
	public function findEnabledForSite(int $siteId, bool $autoTriggerOnly = false): array
	{
		$targets = $this->findBy(['site' => (string) $siteId], ['id' => 'ASC'], null, null, ['filterBySite' => false]);
		$result = [];
		foreach ($targets as $target) {
			if (!$target->isEnabled()) {
				continue;
			}
			if ($autoTriggerOnly && !$target->isAutoTriggerOnPublish()) {
				continue;
			}
			$result[] = $target;
		}

		return $result;
	}
}
