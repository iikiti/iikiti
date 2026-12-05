<?php

declare(strict_types=1);

namespace iikiti\Extension\Captcha\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class CaptchaTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'captcha_site_configs',
				owner: 'iikiti-captcha',
				label: 'CAPTCHA Site Configs',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'provider_options', type: 'json', sensitive: true),
				],
			),
		];
	}
}
