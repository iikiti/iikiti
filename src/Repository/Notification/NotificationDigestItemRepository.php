<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Notification;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Notification\NotificationDigestItem;

/**
 * @extends ServiceEntityRepository<NotificationDigestItem>
 */
class NotificationDigestItemRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, NotificationDigestItem::class);
	}
}
