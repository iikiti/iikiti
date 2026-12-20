<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Notification;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Notification\UserNotificationPreference;

/**
 * @extends ServiceEntityRepository<UserNotificationPreference>
 */
class UserNotificationPreferenceRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, UserNotificationPreference::class);
	}

	/**
	 * Batch-loads all preference rows for a set of users (preventing N+1).
	 *
	 * @param list<int> $userIds
	 *
	 * @return list<UserNotificationPreference>
	 */
	public function findForUsers(array $userIds): array
	{
		if ([] === $userIds) {
			return [];
		}

		/** @var list<UserNotificationPreference> */
		return $this->createQueryBuilder('p')->
			where('p.userId IN (:userIds)')->
			setParameter('userIds', array_values(array_unique($userIds)))->
			getQuery()->
			getResult();
	}
}
