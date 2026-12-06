<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class CommentsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'comment_notification_rules',
				owner: 'iikiti-comments',
				label: 'Comment Notification Rules',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('trigger_events', 'json', 'Trigger Events'),
					new TableColumnDefinition('recipient_mode', 'string', 'Recipient Mode'),
					new TableColumnDefinition('recipient_emails', 'json', 'Recipient Emails', sensitive: true),
					new TableColumnDefinition('subject_template', 'string', 'Subject Template'),
					new TableColumnDefinition('body_template', 'text', 'Body Template'),
					new TableColumnDefinition('object_types', 'json', 'Object Types'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'comment_notification_deliveries',
				owner: 'iikiti-comments',
				label: 'Comment Notification Deliveries',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('rule_id', 'bigint', 'Rule ID'),
					new TableColumnDefinition('comment_id', 'bigint', 'Comment ID'),
					new TableColumnDefinition('event_type', 'string', 'Event Type'),
					new TableColumnDefinition('recipient', 'string', 'Recipient', sensitive: true),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('attempts', 'integer', 'Attempts'),
					new TableColumnDefinition('last_error', 'text', 'Last Error', sensitive: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('sent_at', 'datetime', 'Sent At'),
				],
			),
			new TableDefinition(
				name: 'comment_integration_rules',
				owner: 'iikiti-comments',
				label: 'Comment Integration Rules',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('provider_key', 'string', 'Provider Key'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('trigger_events', 'json', 'Trigger Events'),
					new TableColumnDefinition('object_types', 'json', 'Object Types'),
					new TableColumnDefinition('config_json', 'json', 'Config JSON', sensitive: true),
					new TableColumnDefinition('field_mapping', 'json', 'Field Mapping'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'comment_integration_deliveries',
				owner: 'iikiti-comments',
				label: 'Comment Integration Deliveries',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('rule_id', 'bigint', 'Rule ID'),
					new TableColumnDefinition('comment_id', 'bigint', 'Comment ID'),
					new TableColumnDefinition('event_type', 'string', 'Event Type'),
					new TableColumnDefinition('provider_key', 'string', 'Provider Key'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('attempts', 'integer', 'Attempts'),
					new TableColumnDefinition('last_error', 'text', 'Last Error', sensitive: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('completed_at', 'datetime', 'Completed At'),
				],
			),
		];
	}
}
