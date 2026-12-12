<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Repository;

use iikiti\CMS\Repository\ObjectRepository;
use iikiti\Extension\Communications\Entity\EmailTemplate;

/**
 * @extends ObjectRepository<EmailTemplate>
 */
class EmailTemplateRepository extends ObjectRepository
{
	protected static function getEntityClass(): string
	{
		return EmailTemplate::class;
	}
}
