<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Webhook;

use iikiti\CMS\Webhook\WebhookEventDescriptor;
use iikiti\CMS\Webhook\WebhookEventProviderInterface;

final readonly class EcommerceWebhookEventProvider implements WebhookEventProviderInterface
{
	#[\Override]
	public function getWebhookEvents(): array
	{
		$orderExample = [
			'order_id' => 1001,
			'order_number' => 'ORD-1001',
			'state' => 'paid',
			'currency' => 'USD',
			'total_minor' => 4999,
		];

		return [
			new WebhookEventDescriptor('ecommerce.order.placed', 'E-Commerce', 'Order Placed', 'Fired when a checkout creates a new order.', $orderExample),
			new WebhookEventDescriptor('ecommerce.order.paid', 'E-Commerce', 'Order Paid', 'Fired when an order payment is confirmed.', $orderExample),
			new WebhookEventDescriptor('ecommerce.order.modified', 'E-Commerce', 'Order Modified', 'Fired when a customer modifies an order within the allowed window.', $orderExample),
			new WebhookEventDescriptor('ecommerce.order.cancelled', 'E-Commerce', 'Order Cancelled', 'Fired when an order is cancelled.', $orderExample),
			new WebhookEventDescriptor('ecommerce.order.refunded', 'E-Commerce', 'Order Refunded', 'Fired when a partial or full refund is issued.', $orderExample),
			new WebhookEventDescriptor('ecommerce.shipment.dispatched', 'E-Commerce', 'Shipment Dispatched', 'Fired when a shipment leaves the warehouse.', ['shipment_id' => 50, 'order_id' => 1001, 'tracking_number' => '1Z999AA10123456784']),
			new WebhookEventDescriptor('ecommerce.rma.approved', 'E-Commerce', 'RMA Approved', 'Fired when a return merchandise authorization is approved.', ['rma_id' => 12, 'order_id' => 1001, 'state' => 'approved']),
			new WebhookEventDescriptor('ecommerce.inventory.low_stock', 'E-Commerce', 'Low Stock Detected', 'Fired when variant stock falls below threshold.', ['variant_id' => 7, 'sku' => 'TSHIRT-M-BLK', 'available' => 3]),
			new WebhookEventDescriptor('ecommerce.inventory.restocked', 'E-Commerce', 'Inventory Restocked', 'Fired when an out-of-stock variant becomes available again.', ['variant_id' => 7, 'previous_available' => 0, 'new_available' => 25]),
			new WebhookEventDescriptor('ecommerce.cart.abandoned', 'E-Commerce', 'Cart Abandoned', 'Fired when a consented cart enters abandoned-cart recovery.', ['cart_id' => 42, 'step' => 1]),
			new WebhookEventDescriptor('ecommerce.cart.recovered', 'E-Commerce', 'Cart Recovered', 'Fired when an abandoned cart converts into a placed order.', ['cart_id' => 42, 'order_id' => 1001]),
			new WebhookEventDescriptor('ecommerce.gift_card.issued', 'E-Commerce', 'Gift Card Issued', 'Fired when a new gift card is issued.', ['gift_card_id' => 10, 'code_last4' => 'ABCD', 'amount_minor' => 5000, 'currency' => 'USD']),
			new WebhookEventDescriptor('ecommerce.gift_card.redeemed', 'E-Commerce', 'Gift Card Redeemed', 'Fired when a gift card is redeemed at checkout.', ['gift_card_id' => 10, 'order_id' => 1001, 'amount_minor' => 2500, 'currency' => 'USD']),
			new WebhookEventDescriptor('ecommerce.review.published', 'E-Commerce', 'Product Review Published', 'Fired when a product review is approved and published.', ['product_id' => 99, 'comment_id' => 501, 'rating' => 5, 'verified_buyer' => true]),
			new WebhookEventDescriptor('ecommerce.subscription.created', 'E-Commerce', 'Subscription Created', 'Fired when a new recurring subscription is created.', ['subscription_id' => 1, 'plan_id' => 2, 'state' => 'active']),
			new WebhookEventDescriptor('ecommerce.subscription.renewed', 'E-Commerce', 'Subscription Renewed', 'Fired when a subscription renews for a new billing cycle.', ['subscription_id' => 1, 'order_id' => 1002]),
			new WebhookEventDescriptor('ecommerce.subscription.past_due', 'E-Commerce', 'Subscription Past Due', 'Fired when a subscription renewal payment fails.', ['subscription_id' => 1, 'dunning_attempt_count' => 1]),
			new WebhookEventDescriptor('ecommerce.subscription.cancelled', 'E-Commerce', 'Subscription Cancelled', 'Fired when a subscription is cancelled.', ['subscription_id' => 1, 'state' => 'cancelled']),
		];
	}
}
