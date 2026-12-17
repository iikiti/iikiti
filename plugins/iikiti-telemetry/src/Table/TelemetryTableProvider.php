<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\Telemetry\Entity\TelemetryDailyRollup;
use iikiti\Extension\Telemetry\Entity\TelemetryQueryPatternRollup;

final class TelemetryTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'telemetry_daily_rollups',
				owner: 'iikiti-telemetry',
				label: 'Telemetry Daily Rollups',
				entityClass: TelemetryDailyRollup::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
			new TableDefinition(
				name: 'telemetry_query_pattern_rollups',
				owner: 'iikiti-telemetry',
				label: 'Telemetry Query Pattern Rollups',
				entityClass: TelemetryQueryPatternRollup::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
		];
	}
}
