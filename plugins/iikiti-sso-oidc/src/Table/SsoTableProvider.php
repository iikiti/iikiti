<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Entity\SsoReplayAssertion;
use iikiti\Extension\SsoOidc\Entity\SsoUserIdentity;
use iikiti\Extension\SsoOidc\SsoOidcBundle;

final class SsoTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'sso_providers',
				owner: SsoOidcBundle::PLUGIN_SLUG,
				label: 'SSO Providers',
				entityClass: SsoProvider::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'config', type: 'json', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'sso_user_identities',
				owner: SsoOidcBundle::PLUGIN_SLUG,
				label: 'SSO User Identities',
				entityClass: SsoUserIdentity::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: null,
				auditPolicy: TableAuditPolicy::ENABLED,
			),
			new TableDefinition(
				name: 'sso_replay_assertions',
				owner: SsoOidcBundle::PLUGIN_SLUG,
				label: 'SSO Replay Assertions',
				entityClass: SsoReplayAssertion::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: null,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
		];
	}
}
