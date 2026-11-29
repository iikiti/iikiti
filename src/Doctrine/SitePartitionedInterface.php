<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine;

/**
 * A row stored in a table partitioned by `LIST (site_id)` and then by calendar
 * quarter of `created_date`. Writers use this to create the needed partitions.
 */
interface SitePartitionedInterface
{
	/** Name of the unqualified partitioned root table (see SitePartitionManager::ROOT_TABLES). */
	public function partitionRoot(): string;

	public function getSiteId(): int|string;

	public function getCreatedDate(): ?\DateTimeInterface;
}
