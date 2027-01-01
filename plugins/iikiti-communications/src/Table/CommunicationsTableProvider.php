<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\Communications\Entity\CommDripEnrollment;
use iikiti\Extension\Communications\Entity\CommListMembership;
use iikiti\Extension\Communications\Entity\CommMessage;
use iikiti\Extension\Communications\Entity\CommMessageEvent;
use iikiti\Extension\Communications\Entity\CommSubscriber;
use iikiti\Extension\Communications\Entity\CommSuppression;
use iikiti\Extension\Communications\Entity\CommWebhookEvent;

final class CommunicationsTableProvider implements TableProviderInterface
{
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'comm_subscribers',
				owner: 'iikiti-communications',
				label: 'Email Subscribers',
				entityClass: CommSubscriber::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'email', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'email_hash', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'status', type: 'string'),
					new TableColumnDefinition(name: 'locale', type: 'string'),
				],
			),
			new TableDefinition(
				name: 'comm_list_memberships',
				owner: 'iikiti-communications',
				label: 'Subscriber List Memberships',
				entityClass: CommListMembership::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'list_id', type: 'bigint'),
					new TableColumnDefinition(name: 'subscriber_id', type: 'bigint'),
					new TableColumnDefinition(name: 'status', type: 'string'),
					new TableColumnDefinition(name: 'confirm_token_hash', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'ip_hash', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'ua_hash', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'comm_messages',
				owner: 'iikiti-communications',
				label: 'Outbound Email Messages',
				entityClass: CommMessage::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'sender_key', type: 'string'),
					new TableColumnDefinition(name: 'category', type: 'string'),
					new TableColumnDefinition(name: 'recipient', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'recipient_hash', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'subject', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'recipients_json', type: 'json', sensitive: true),
					new TableColumnDefinition(name: 'payload_encrypted', type: 'text', sensitive: true),
					new TableColumnDefinition(name: 'status', type: 'string'),
					new TableColumnDefinition(name: 'attempt_count', type: 'integer'),
					new TableColumnDefinition(name: 'last_error_code', type: 'string'),
					new TableColumnDefinition(name: 'last_provider_key', type: 'string'),
				],
			),
			new TableDefinition(
				name: 'comm_webhook_events',
				owner: 'iikiti-communications',
				label: 'Inbound Delivery Webhook Events',
				entityClass: CommWebhookEvent::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'transport_id', type: 'bigint'),
					new TableColumnDefinition(name: 'provider_event_id', type: 'string'),
					new TableColumnDefinition(name: 'status', type: 'string'),
				],
			),
			new TableDefinition(
				name: 'comm_message_events',
				owner: 'iikiti-communications',
				label: 'Email Delivery Events',
				entityClass: CommMessageEvent::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'message_id', type: 'bigint'),
					new TableColumnDefinition(name: 'type', type: 'string'),
				],
			),
			new TableDefinition(
				name: 'comm_suppressions',
				owner: 'iikiti-communications',
				label: 'Email Suppressions',
				entityClass: CommSuppression::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'email_hash', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'reason', type: 'string'),
				],
			),
			new TableDefinition(
				name: 'comm_drip_enrollments',
				owner: 'iikiti-communications',
				label: 'Drip Campaign Enrollments',
				entityClass: CommDripEnrollment::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'campaign_id', type: 'bigint'),
					new TableColumnDefinition(name: 'subscriber_id', type: 'bigint'),
					new TableColumnDefinition(name: 'status', type: 'string'),
				],
			),
		];
	}
}
