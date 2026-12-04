<?php

declare(strict_types=1);

namespace iikiti\Extension\CspReporting\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\CspReporting\Entity\CspReport;

final class CspReportingTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'csp_reports',
				owner: 'iikiti-csp-reporting',
				label: 'CSP Reports',
				entityClass: CspReport::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
		];
	}
}
