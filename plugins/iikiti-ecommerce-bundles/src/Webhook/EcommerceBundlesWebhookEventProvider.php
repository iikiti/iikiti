<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Webhook;

use iikiti\CMS\Webhook\WebhookEventDescriptor;
use iikiti\CMS\Webhook\WebhookEventProviderInterface;

final readonly class EcommerceBundlesWebhookEventProvider implements WebhookEventProviderInterface
{
	#[\Override]
	public function getWebhookEvents(): array
	{
		return [
			new WebhookEventDescriptor(
				eventKey: 'ecommerce.bundle.order_kitted',
				category: 'ecommerce',
				label: 'Bundle Order Kitted',
				description: 'Fired when component inventory is reserved for a bundle order line.',
				examplePayload: [
					'site_id' => 1,
					'order_id' => 1001,
					'order_item_id' => 2001,
					'bundle_id' => 10,
					'bundle_quantity' => 1,
				],
			),
			new WebhookEventDescriptor(
				eventKey: 'ecommerce.upsell.accepted',
				category: 'ecommerce',
				label: 'Upsell Offer Accepted',
				description: 'Fired when a customer accepts a cart, checkout, or post-purchase upsell offer.',
				examplePayload: [
					'site_id' => 1,
					'rule_id' => 5,
					'placement' => 'post_purchase',
					'target_variant_id' => 42,
					'mode' => 'express_cart',
				],
			),
		];
	}
}
