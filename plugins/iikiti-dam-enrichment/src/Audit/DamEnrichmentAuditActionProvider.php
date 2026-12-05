<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class DamEnrichmentAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'dam_proposal_approved',
			'dam_proposal_published',
			'dam_proposal_rejected',
			'dam_enrichment_triggered',
		];
	}
}
