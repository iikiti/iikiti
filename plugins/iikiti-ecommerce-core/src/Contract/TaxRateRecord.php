<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

final readonly class TaxRateRecord
{
	public const LEVEL_NATIONAL = 'national';
	public const LEVEL_REGIONAL = 'regional';
	public const LEVEL_LOCAL = 'local';

	public function __construct(
		public string $taxClassCode,
		public string $level,
		public string $countryCode,
		public ?string $regionCode,
		public ?string $postalPrefix,
		public int $ratePpm,
		public bool $isCompound,
		public int $priority,
		public string $label,
		public ?\DateTimeImmutable $effectiveFrom = null,
		public ?\DateTimeImmutable $effectiveTo = null,
	) {
	}
}
