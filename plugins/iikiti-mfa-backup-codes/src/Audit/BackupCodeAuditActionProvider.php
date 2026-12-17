<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaBackupCodes\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class BackupCodeAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'mfa_backup_codes_generated',
		];
	}
}
