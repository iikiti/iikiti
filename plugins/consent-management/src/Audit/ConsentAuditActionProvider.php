<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class ConsentAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'consent_granted',
			'consent_updated',
		];
	}
}
