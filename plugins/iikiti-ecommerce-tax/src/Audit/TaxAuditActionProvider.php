<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class TaxAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'tax_rate_synced',
			'tax_source_updated',
			'tax_exemption_changed',
		];
	}
}
