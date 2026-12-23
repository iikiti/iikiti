<?php

declare(strict_types=1);

namespace iikiti\CMS\Geo;

/**
 * Coarse, privacy-safe geographic context for a visitor request or IP lookup.
 *
 * Intentionally excludes city, postal code, coordinates, ASN, and client IP so
 * callers can safely expose or log this value object without retaining PII.
 */
final readonly class GeoLocation
{
	public function __construct(
		public ?string $country = null,
		public ?string $region = null,
		public ?string $continent = null,
		public bool $isEu = false,
		public string $source = 'none',
	) {
	}

	public static function empty(): self
	{
		return new self();
	}

	public function isEmpty(): bool
	{
		return null === $this->country || '' === $this->country;
	}

	/**
	 * Returns ISO 3166-2 `CC-RR` format when both country and region are present.
	 */
	public function getRegionKey(): ?string
	{
		if (null === $this->country || '' === $this->country || null === $this->region || '' === $this->region) {
			return null;
		}

		return strtoupper($this->country).'-'.strtoupper($this->region);
	}

	/**
	 * @return array{country: ?string, region: ?string, continent: ?string, isEu: bool, source: string}
	 */
	public function toPublicArray(): array
	{
		return [
			'country' => $this->country,
			'region' => $this->region,
			'continent' => $this->continent,
			'isEu' => $this->isEu,
			'source' => $this->source,
		];
	}
}
