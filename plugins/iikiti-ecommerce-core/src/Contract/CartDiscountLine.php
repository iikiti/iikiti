<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

/**
 * Immutable discount line returned by CartDiscountEvaluatorInterface implementations.
 * amountMinor is always a positive integer representing the minor-unit amount deducted.
 */
final readonly class CartDiscountLine
{
	public function __construct(
		public string $type,
		public string $label,
		public int $amountMinor,
		public ?string $referenceCode = null,
	) {
		if ($amountMinor < 0) {
			throw new \InvalidArgumentException('Cart discount amountMinor must be non-negative.');
		}
	}
}
