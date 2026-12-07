<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

final readonly class TaxRateDataset
{
	/**
	 * @param list<TaxRateRecord> $records
	 */
	public function __construct(
		public string $version,
		public array $records,
		public ?string $etag = null,
		public ?string $lastModifiedHeader = null,
	) {
	}
}
