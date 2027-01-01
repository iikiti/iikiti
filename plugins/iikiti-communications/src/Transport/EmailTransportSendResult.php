<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

/**
 * Result returned by an EmailTransportProviderInterface after accepting a message for delivery.
 */
final readonly class EmailTransportSendResult
{
	public function __construct(
		public ?string $providerMessageId = null,
	) {
	}
}
