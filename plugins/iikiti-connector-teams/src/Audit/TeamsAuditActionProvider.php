<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorTeams\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class TeamsAuditActionProvider implements AuditActionProviderInterface
{
	public const ALERT_SENT = 'teams_alert_sent';
	public const ALERT_FAILED = 'teams_alert_failed';

	#[\Override]
	public function getAuditActions(): array
	{
		return [self::ALERT_SENT, self::ALERT_FAILED];
	}
}
