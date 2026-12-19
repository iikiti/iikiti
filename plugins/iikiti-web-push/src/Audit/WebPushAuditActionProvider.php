<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class WebPushAuditActionProvider implements AuditActionProviderInterface
{
	/** @return list<string> */
	public function getAuditActions(): array
	{
		return [
			'web_push_vapid_generated',
			'web_push_vapid_rotated',
			'web_push_topic_saved',
			'web_push_topic_deleted',
			'web_push_subscription_revoked',
			'web_push_campaign_created',
			'web_push_campaign_sent',
			'web_push_campaign_cancelled',
			'web_push_test_sent',
		];
	}
}
