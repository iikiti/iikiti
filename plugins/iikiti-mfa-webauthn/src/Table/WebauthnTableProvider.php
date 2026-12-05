<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\MfaWebauthn\Entity\WebauthnCredential;
use iikiti\Extension\MfaWebauthn\MfaWebauthnBundle;

final class WebauthnTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'webauthn_credentials',
				owner: MfaWebauthnBundle::PLUGIN_SLUG,
				label: 'WebAuthn Credentials',
				entityClass: WebauthnCredential::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: null,
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'credential_id', type: 'text', sensitive: true),
					new TableColumnDefinition(name: 'public_key_cose', type: 'text', sensitive: true),
					new TableColumnDefinition(name: 'user_handle', type: 'string', sensitive: true),
				],
			),
		];
	}
}
