<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

final readonly class AddressSuggestion
{
	public function __construct(
		public string $placeId,
		public string $label,
		public string $line1,
		public ?string $line2,
		public string $city,
		public ?string $state,
		public string $postalCode,
		public string $countryCode,
	) {
	}

	/**
	 * @return array{placeId: string, label: string, line1: string, line2: string|null, city: string, state: string|null, postalCode: string, countryCode: string}
	 */
	public function toArray(): array
	{
		return [
			'placeId' => $this->placeId,
			'label' => $this->label,
			'line1' => $this->line1,
			'line2' => $this->line2,
			'city' => $this->city,
			'state' => $this->state,
			'postalCode' => $this->postalCode,
			'countryCode' => $this->countryCode,
		];
	}
}
