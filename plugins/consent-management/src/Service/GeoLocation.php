<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

final readonly class GeoLocation
{
	public function __construct(
		public ?string $country = null,
		public ?string $region = null,
		public string $source = 'none',
	) {
	}

	public function isEmpty(): bool
	{
		return null === $this->country || '' === $this->country;
	}
}
