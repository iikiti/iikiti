<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;

final readonly class CheckoutTenderResult
{
	/**
	 * @param list<array{type: string, label: string, amountMinor: int, referenceType: string, referenceId: int}> $adjustments
	 * @param array<string, mixed>                                                                                $metadata
	 */
	public function __construct(
		public Money $appliedAmount,
		public array $adjustments = [],
		public array $metadata = [],
	) {
	}

	public static function none(string $currencyCode): self
	{
		return new self(Money::zero($currencyCode));
	}
}
