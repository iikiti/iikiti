<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class ContentOptimizationAuditActionProvider implements AuditActionProviderInterface
{
	public function getAuditActions(): array
	{
		return [
			'seo_bulk_update',
			'seo_data_import',
			'seo_data_export',
		];
	}
}
