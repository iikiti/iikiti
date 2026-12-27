<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class SyncTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'sync_remotes',
				owner: 'iikiti-sync',
				label: 'Sync Remotes',
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'credential_ciphertext', type: 'text', sensitive: true),
					new TableColumnDefinition(name: 'credential_key_id', type: 'text', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'sync_policies',
				owner: 'iikiti-sync',
				label: 'Sync Policies',
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::ENABLED,
			),
			new TableDefinition(
				name: 'sync_change_log',
				owner: 'iikiti-sync',
				label: 'Sync Change Log',
				primaryKeyColumns: ['xact_id', 'seq'],
				autoIncrementPrimaryKey: false,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
			new TableDefinition(
				name: 'sync_watermarks',
				owner: 'iikiti-sync',
				label: 'Sync Watermarks',
				primaryKeyColumns: ['policy_id', 'direction'],
				autoIncrementPrimaryKey: false,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
			new TableDefinition(
				name: 'sync_leases',
				owner: 'iikiti-sync',
				label: 'Sync Leases',
				primaryKeyColumns: ['peer_instance_id'],
				autoIncrementPrimaryKey: false,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
			new TableDefinition(
				name: 'sync_conflicts',
				owner: 'iikiti-sync',
				label: 'Sync Conflicts',
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::ENABLED,
			),
			new TableDefinition(
				name: 'sync_tombstones',
				owner: 'iikiti-sync',
				label: 'Sync Tombstones',
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
			new TableDefinition(
				name: 'sync_pending_events',
				owner: 'iikiti-sync',
				label: 'Sync Pending Events',
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
		];
	}
}
