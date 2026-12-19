<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

final readonly class PosTerminalPaymentResult
{
	/**
	 * @param array<string, mixed> $metadata
	 */
	public function __construct(
		public string $state,
		public ?string $externalCheckoutId = null,
		public ?string $failureReason = null,
		public ?int $cashChangeMinor = null,
		public array $metadata = [],
	) {
	}
}
