<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Contract;

final readonly class LiveTaxTransactionResult
{
	public function __construct(
		public bool $success,
		public ?string $externalTransactionId = null,
		public ?string $errorMessage = null,
	) {
	}
}
