<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\ConsentManagement\Entity\ConsentGroup;
use iikiti\Extension\ConsentManagement\Entity\ConsentGroupSite;
use iikiti\Extension\ConsentManagement\Entity\ConsentLeakFinding;
use iikiti\Extension\ConsentManagement\Entity\ConsentLeakScan;
use iikiti\Extension\ConsentManagement\Entity\ConsentReceipt;
use iikiti\Extension\ConsentManagement\Entity\ConsentRecord;
use iikiti\Extension\ConsentManagement\Entity\ConsentServiceDefinition;
use iikiti\Extension\ConsentManagement\Entity\ConsentSyncToken;

final class ConsentTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'consent_groups',
				owner: 'consent-management',
				label: 'Consent Groups',
				entityClass: ConsentGroup::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::ENABLED,
			),
			new TableDefinition(
				name: 'consent_group_sites',
				owner: 'consent-management',
				label: 'Consent Group Sites',
				entityClass: ConsentGroupSite::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
			),
			new TableDefinition(
				name: 'consent_services',
				owner: 'consent-management',
				label: 'Consent Services',
				entityClass: ConsentServiceDefinition::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::ENABLED,
			),
			new TableDefinition(
				name: 'consent_records',
				owner: 'consent-management',
				label: 'Consent Records',
				entityClass: ConsentRecord::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('consent_group_id', 'bigint', 'Consent Group ID', filterable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, selectable: true),
					new TableColumnDefinition('user_id', 'bigint', 'User ID', filterable: true, selectable: true),
					new TableColumnDefinition('legal_framework', 'string', 'Legal Framework', filterable: true, selectable: true),
					new TableColumnDefinition('latest_proof_token', 'string', 'Proof Token', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'consent_receipts',
				owner: 'consent-management',
				label: 'Consent Receipts',
				entityClass: ConsentReceipt::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, selectable: true),
					new TableColumnDefinition('event_type', 'string', 'Event Type', filterable: true, selectable: true),
					new TableColumnDefinition('legal_framework', 'string', 'Legal Framework', filterable: true, selectable: true),
					new TableColumnDefinition('proof_token', 'string', 'Proof Token', sensitive: true),
					new TableColumnDefinition('ip_address', 'string', 'IP Address', sensitive: true),
					new TableColumnDefinition('user_agent', 'string', 'User Agent', sensitive: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'consent_sync_tokens',
				owner: 'consent-management',
				label: 'Consent Sync Tokens',
				entityClass: ConsentSyncToken::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
			new TableDefinition(
				name: 'consent_leak_scans',
				owner: 'consent-management',
				label: 'Consent Leak Scans',
				entityClass: ConsentLeakScan::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
			),
			new TableDefinition(
				name: 'consent_leak_findings',
				owner: 'consent-management',
				label: 'Consent Leak Findings',
				entityClass: ConsentLeakFinding::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
			),
		];
	}
}
