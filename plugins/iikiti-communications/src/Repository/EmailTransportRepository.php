<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Repository;

use iikiti\CMS\Repository\ObjectRepository;
use iikiti\Extension\Communications\Entity\EmailTransport;

/**
 * @extends ObjectRepository<EmailTransport>
 */
class EmailTransportRepository extends ObjectRepository
{
	protected static function getEntityClass(): string
	{
		return EmailTransport::class;
	}
}
