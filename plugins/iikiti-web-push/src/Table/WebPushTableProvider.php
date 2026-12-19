<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\WebPush\Entity\WebPushCampaign;
use iikiti\Extension\WebPush\Entity\WebPushDelivery;
use iikiti\Extension\WebPush\Entity\WebPushSubscription;
use iikiti\Extension\WebPush\Entity\WebPushSubscriptionTopic;
use iikiti\Extension\WebPush\Entity\WebPushTopic;
use iikiti\Extension\WebPush\Entity\WebPushVapidKey;

final class WebPushTableProvider implements TableProviderInterface
{
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'web_push_vapid_keys',
				owner: 'iikiti-web-push',
				label: 'Web Push VAPID Keys',
				entityClass: WebPushVapidKey::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'subject', type: 'string'),
					new TableColumnDefinition(name: 'public_key', type: 'string'),
					new TableColumnDefinition(name: 'private_key_encrypted', type: 'text', sensitive: true),
					new TableColumnDefinition(name: 'status', type: 'string'),
				],
			),
			new TableDefinition(
				name: 'web_push_topics',
				owner: 'iikiti-web-push',
				label: 'Web Push Topics',
				entityClass: WebPushTopic::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'slug', type: 'string'),
					new TableColumnDefinition(name: 'name', type: 'string'),
					new TableColumnDefinition(name: 'consent_category', type: 'string'),
					new TableColumnDefinition(name: 'is_default', type: 'boolean'),
					new TableColumnDefinition(name: 'enabled', type: 'boolean'),
				],
			),
			new TableDefinition(
				name: 'web_push_subscriptions',
				owner: 'iikiti-web-push',
				label: 'Web Push Subscriptions',
				entityClass: WebPushSubscription::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'user_id', type: 'bigint'),
					new TableColumnDefinition(name: 'vapid_key_id', type: 'bigint'),
					new TableColumnDefinition(name: 'endpoint', type: 'text', sensitive: true),
					new TableColumnDefinition(name: 'endpoint_hash', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'p256dh', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'auth_token_encrypted', type: 'text', sensitive: true),
					new TableColumnDefinition(name: 'consent_proof_token', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'locale', type: 'string'),
					new TableColumnDefinition(name: 'status', type: 'string'),
				],
			),
			new TableDefinition(
				name: 'web_push_subscription_topics',
				owner: 'iikiti-web-push',
				label: 'Web Push Subscription Topics',
				entityClass: WebPushSubscriptionTopic::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'subscription_id', type: 'bigint'),
					new TableColumnDefinition(name: 'topic_id', type: 'bigint'),
				],
			),
			new TableDefinition(
				name: 'web_push_campaigns',
				owner: 'iikiti-web-push',
				label: 'Web Push Campaigns',
				entityClass: WebPushCampaign::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'title', type: 'string'),
					new TableColumnDefinition(name: 'consent_category', type: 'string'),
					new TableColumnDefinition(name: 'source_type', type: 'string'),
					new TableColumnDefinition(name: 'status', type: 'string'),
					new TableColumnDefinition(name: 'total_targeted', type: 'integer'),
					new TableColumnDefinition(name: 'sent_count', type: 'integer'),
					new TableColumnDefinition(name: 'failed_count', type: 'integer'),
					new TableColumnDefinition(name: 'expired_count', type: 'integer'),
					new TableColumnDefinition(name: 'click_count', type: 'integer'),
				],
			),
			new TableDefinition(
				name: 'web_push_deliveries',
				owner: 'iikiti-web-push',
				label: 'Web Push Deliveries',
				entityClass: WebPushDelivery::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'campaign_id', type: 'bigint'),
					new TableColumnDefinition(name: 'subscription_id', type: 'bigint'),
					new TableColumnDefinition(name: 'status', type: 'string'),
					new TableColumnDefinition(name: 'http_status', type: 'smallint'),
					new TableColumnDefinition(name: 'click_token_hash', type: 'string', sensitive: true),
				],
			),
		];
	}
}
