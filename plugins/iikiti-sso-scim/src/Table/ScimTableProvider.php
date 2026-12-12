<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Entity\ScimResource;
use iikiti\Extension\SsoScim\SsoScimBundle;

final class ScimTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'scim_clients',
				owner: SsoScimBundle::PLUGIN_SLUG,
				label: 'SCIM Provisioning Clients',
				entityClass: ScimClient::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'token_hash', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'previous_token_hash', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'scim_resources',
				owner: SsoScimBundle::PLUGIN_SLUG,
				label: 'SCIM Provisioned Resources',
				entityClass: ScimResource::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: null,
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'attributes', type: 'json', sensitive: true),
				],
			),
		];
	}
}
