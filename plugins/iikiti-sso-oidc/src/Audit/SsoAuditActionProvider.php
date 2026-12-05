<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class SsoAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'sso_provider_created',
			'sso_provider_updated',
			'sso_provider_deleted',
			'sso_login_succeeded',
			'sso_login_failed',
			'sso_user_jit_provisioned',
			'sso_identity_linked',
			'sso_identity_unlinked',
			'sso_roles_synced',
			'sso_groups_synced',
		];
	}
}
