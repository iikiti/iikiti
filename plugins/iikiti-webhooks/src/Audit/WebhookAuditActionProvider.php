<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class WebhookAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'webhook_sub_created',
			'webhook_sub_updated',
			'webhook_sub_deleted',
			'webhook_secret_revealed',
			'webhook_secret_rotated',
			'webhook_delivery_replayed',
			'webhook_test_sent',
		];
	}
}
