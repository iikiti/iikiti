<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\Webhooks\Entity\WebhookDelivery;
use iikiti\Extension\Webhooks\Entity\WebhookDeliveryAttempt;
use iikiti\Extension\Webhooks\Entity\WebhookSubscription;

final class WebhooksTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'webhook_subscriptions',
				owner: 'iikiti-webhooks',
				label: 'Webhook Subscriptions',
				entityClass: WebhookSubscription::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'signing_secret_encrypted', type: 'text', sensitive: true),
					new TableColumnDefinition(name: 'previous_secret_encrypted', type: 'text', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'webhook_deliveries',
				owner: 'iikiti-webhooks',
				label: 'Webhook Deliveries',
				entityClass: WebhookDelivery::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
			),
			new TableDefinition(
				name: 'webhook_delivery_attempts',
				owner: 'iikiti-webhooks',
				label: 'Webhook Delivery Attempts',
				entityClass: WebhookDeliveryAttempt::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: null,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
		];
	}
}
