<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class RedirectsAuditActionProvider implements AuditActionProviderInterface
{
	/**
	 * @return list<string>
	 */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'redirect_create',
			'redirect_update',
			'redirect_delete',
			'redirect_import',
			'redirect_auto_create',
			'not_found_clear',
			'not_found_resolve',
			'not_found_ignored',
			'not_found_deleted',
			'not_found_pruned',
			'redirect_settings_update',
		];
	}
}
