<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Exception;

/**
 * Thrown by fail-closed live tax calculators when the remote tax engine
 * cannot be reached or returns an error during checkout.
 */
final class TaxCalculationUnavailableException extends \RuntimeException
{
	public function __construct(
		string $message = 'Tax calculation service is temporarily unavailable.',
		public readonly ?string $providerCode = null,
		int $code = 0,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, $code, $previous);
	}
}
