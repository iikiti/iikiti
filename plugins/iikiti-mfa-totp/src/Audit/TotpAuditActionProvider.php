<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaTotp\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class TotpAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'mfa_totp_enrolled',
			'mfa_totp_disabled',
		];
	}
}
