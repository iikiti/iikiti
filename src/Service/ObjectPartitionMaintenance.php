<?php

declare(strict_types=1);

namespace iikiti\CMS\Service;

use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Repository\Object\SiteRepository;

/** Pre-creates the current and next three quarters for every known site, for every site-partitioned root table. */
final readonly class ObjectPartitionMaintenance
{
	public function __construct(
		private SitePartitionManager $partitions,
		private SiteRepository $sites,
	) {
	}

	/** @return int number of (root table, site, quarter) combinations ensured */
	public function ensureUpcoming(): int
	{
		$siteIds = ['0' => '0'];
		foreach ($this->sites->findAll() as $site) {
			if (null !== $site->getId()) {
				$siteId = SitePartitionManager::normalizeSiteId($site->getId());
				$siteIds[$siteId] = $siteId;
			}
		}

		$quarter = self::quarterStart(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		foreach (SitePartitionManager::ROOT_TABLES as $rootTable) {
			foreach ($siteIds as $siteId) {
				for ($offset = 0; $offset < 4; ++$offset) {
					$this->partitions->ensurePartition($rootTable, $siteId, $quarter->modify(sprintf('+%d months', 3 * $offset)));
				}
			}
		}

		return count($siteIds) * 4 * count(SitePartitionManager::ROOT_TABLES);
	}

	private static function quarterStart(\DateTimeImmutable $date): \DateTimeImmutable
	{
		$month = intdiv((int) $date->format('n') - 1, 3) * 3 + 1;

		return $date->setDate((int) $date->format('Y'), $month, 1)->setTime(0, 0);
	}
}
