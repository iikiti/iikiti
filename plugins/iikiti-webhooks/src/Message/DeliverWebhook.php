<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Message;

/**
 * Asynchronous Messenger command to deliver a single persisted WebhookDelivery.
 */
final readonly class DeliverWebhook
{
	public function __construct(
		public int $deliveryId,
	) {
	}
}
