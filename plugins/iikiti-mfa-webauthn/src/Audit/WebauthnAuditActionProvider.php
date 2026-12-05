<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class WebauthnAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'webauthn_credential_registered',
			'webauthn_credential_renamed',
			'webauthn_credential_revoked',
			'webauthn_auth_succeeded',
			'webauthn_auth_failed',
			'webauthn_clone_detected',
		];
	}
}
