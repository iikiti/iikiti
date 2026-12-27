<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class DirectoryAuditActionProvider implements AuditActionProviderInterface
{
	public function getAuditActions(): array
	{
		return [
			'directory_profile_saved',
			'directory_submission_created',
			'directory_entry_owner_updated',
			'directory_token_issued',
			'directory_token_revoked',
			'directory_reindexed',
		];
	}
}
