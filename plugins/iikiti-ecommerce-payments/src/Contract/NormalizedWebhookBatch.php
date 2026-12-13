<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Contract;

final readonly class NormalizedWebhookBatch
{
	/**
	 * @param list<NormalizedWebhookEvent> $events
	 */
	public function __construct(
		public array $events,
		public ?string $ackBody = null,
		public int $ackStatus = 202,
	) {
	}
}
