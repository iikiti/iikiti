<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class TaxProvidersAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'tax_provider_config_saved',
			'tax_provider_creds_saved',
			'tax_transaction_committed',
			'tax_transaction_voided',
			'tax_transaction_failed',
			'tax_vat_validated',
		];
	}
}
