<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Message;

final readonly class ProcessDeliveryEventMessage
{
	/**
	 * @param array<string, mixed> $meta
	 */
	public function __construct(
		public int $transportId,
		public int $transportSiteId,
		public string $providerEventId,
		public string $eventType,
		public ?string $providerMessageId,
		public ?string $recipientEmail,
		public int $occurredAtTimestamp,
		public array $meta = [],
	) {
	}
}
