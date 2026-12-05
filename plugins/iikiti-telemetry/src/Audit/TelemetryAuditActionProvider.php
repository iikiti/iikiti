<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class TelemetryAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'telemetry_report_sent',
		];
	}
}
