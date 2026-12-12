<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Repository;

use iikiti\CMS\Repository\ObjectRepository;
use iikiti\Extension\Communications\Entity\EmailCampaign;

/**
 * @extends ObjectRepository<EmailCampaign>
 */
class EmailCampaignRepository extends ObjectRepository
{
	protected static function getEntityClass(): string
	{
		return EmailCampaign::class;
	}
}
