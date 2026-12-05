<?php

declare(strict_types=1);

namespace iikiti\Extension\MarketingAttribution\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class AttributionAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'attribution_config_updated',
		];
	}
}
