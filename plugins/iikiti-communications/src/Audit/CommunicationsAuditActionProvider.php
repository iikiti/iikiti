<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class CommunicationsAuditActionProvider implements AuditActionProviderInterface
{
	public function getAuditActions(): array
	{
		return [
			'comm_template_published',
			'comm_template_fallback',
			'comm_hub_fallback',
			'comm_transport_changed',
			'comm_transport_secret_set',
			'comm_sender_policy_changed',
			'comm_suppression_added',
			'comm_suppression_removed',
			'comm_list_changed',
			'comm_subscribers_imported',
			'comm_subscribers_exported',
			'comm_campaign_scheduled',
			'comm_campaign_cancelled',
			'comm_test_sent',
			'comm_message_resent',
		];
	}
}
