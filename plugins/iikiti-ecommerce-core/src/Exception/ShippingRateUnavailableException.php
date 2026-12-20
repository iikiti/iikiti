<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Exception;

/**
 * Thrown by fail-closed live shipping rate providers when the remote carrier
 * cannot be reached or returns an error during checkout.
 */
class ShippingRateUnavailableException extends \RuntimeException
{
	public function __construct(
		string $message = 'Shipping carrier rate service is unavailable.',
		private readonly bool $failClosed = false,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}

	public function isFailClosed(): bool
	{
		return $this->failClosed;
	}
}
