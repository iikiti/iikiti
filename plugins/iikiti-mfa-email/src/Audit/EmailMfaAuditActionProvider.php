<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaEmail\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class EmailMfaAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'mfa_email_enabled',
			'mfa_email_disabled',
		];
	}
}
