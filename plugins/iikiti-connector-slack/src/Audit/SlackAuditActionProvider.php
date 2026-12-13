<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSlack\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class SlackAuditActionProvider implements AuditActionProviderInterface
{
	public const ALERT_SENT = 'slack_alert_sent';
	public const ALERT_FAILED = 'slack_alert_failed';

	#[\Override]
	public function getAuditActions(): array
	{
		return [self::ALERT_SENT, self::ALERT_FAILED];
	}
}
