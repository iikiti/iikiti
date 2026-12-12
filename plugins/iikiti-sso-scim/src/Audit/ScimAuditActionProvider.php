<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class ScimAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'scim_client_created',
			'scim_client_updated',
			'scim_client_deleted',
			'scim_token_rotated',
			'scim_auth_failed',
			'scim_user_created',
			'scim_user_adopted',
			'scim_user_updated',
			'scim_user_deactivated',
			'scim_user_reactivated',
			'scim_user_deprovisioned',
			'scim_identity_change_suppressed',
			'scim_group_created',
			'scim_group_updated',
			'scim_group_deleted',
			'scim_group_members_changed',
			'scim_roles_synced',
			'scim_role_unmapped',
			'scim_bulk_processed',
		];
	}
}
