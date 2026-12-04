<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\DamEnrichment\Entity\DamEnrichmentProposal;

final class DamEnrichmentTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'dam_enrichment_proposals',
				owner: 'iikiti-dam-enrichment',
				label: 'DAM Enrichment Proposals',
				entityClass: DamEnrichmentProposal::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::ENABLED,
			),
		];
	}
}
