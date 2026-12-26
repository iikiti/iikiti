<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class BrandPortalAuditActionProvider implements AuditActionProviderInterface
{
	/**
	 * @return list<string>
	 */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'brand_portal_save',
			'brand_portal_delete',
			'brand_share_create',
			'brand_share_revoke',
			'brand_download_approve',
			'brand_download_reject',
		];
	}
}
