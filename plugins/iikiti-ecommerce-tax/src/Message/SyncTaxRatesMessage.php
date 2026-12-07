<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Message;

final readonly class SyncTaxRatesMessage
{
	public function __construct(
		public int $siteId,
		public string $sourceCode,
	) {
	}
}
