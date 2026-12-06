<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class AkismetTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'akismet_site_configs',
				owner: 'iikiti-spam-akismet',
				label: 'Akismet Site Configs',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'enabled', type: 'boolean'),
					new TableColumnDefinition(name: 'blog_url', type: 'string'),
					new TableColumnDefinition(name: 'fail_mode', type: 'string'),
					new TableColumnDefinition(name: 'send_feedback', type: 'boolean'),
					new TableColumnDefinition(name: 'firewall_strike_on_fail', type: 'boolean'),
					new TableColumnDefinition(name: 'test_mode', type: 'boolean'),
				],
			),
		];
	}
}
