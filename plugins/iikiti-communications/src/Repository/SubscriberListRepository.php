<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Repository;

use iikiti\CMS\Repository\ObjectRepository;
use iikiti\Extension\Communications\Entity\SubscriberList;

/**
 * @extends ObjectRepository<SubscriberList>
 */
class SubscriberListRepository extends ObjectRepository
{
	protected static function getEntityClass(): string
	{
		return SubscriberList::class;
	}
}
