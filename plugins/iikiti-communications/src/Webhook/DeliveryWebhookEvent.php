<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Webhook;

final readonly class DeliveryWebhookEvent
{
	public const string TYPE_DELIVERED = 'delivered';
	public const string TYPE_BOUNCE_HARD = 'bounce_hard';
	public const string TYPE_BOUNCE_SOFT = 'bounce_soft';
	public const string TYPE_COMPLAINT = 'complaint';
	public const string TYPE_UNSUBSCRIBE = 'unsubscribe';

	/**
	 * @param array<string, mixed> $meta
	 */
	public function __construct(
		public string $providerEventId,
		public string $eventType,
		public ?string $providerMessageId,
		public ?string $recipientEmail,
		public \DateTimeImmutable $occurredAt,
		public array $meta = [],
	) {
	}
}
