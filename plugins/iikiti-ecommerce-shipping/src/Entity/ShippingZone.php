<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_shipping_zones')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_ship_zone_site_code', columns: ['site_id', 'code'])]
class ShippingZone
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'code', type: Types::STRING, length: 64)]
	private string $code;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 191)]
	private string $name;

	/** @var list<string> */
	#[ORM\Column(name: 'countries_json', type: Types::JSON)]
	private array $countriesJson = [];

	/** @var array<string, list<string>> */
	#[ORM\Column(name: 'states_json', type: Types::JSON)]
	private array $statesJson = [];

	/** @var list<string> */
	#[ORM\Column(name: 'postal_prefixes_json', type: Types::JSON)]
	private array $postalPrefixesJson = [];

	#[ORM\Column(name: 'is_fallback', type: Types::BOOLEAN)]
	private bool $isFallback = false;

	public function __construct(int $siteId, string $code, string $name)
	{
		$this->siteId = $siteId;
		$this->code = substr(trim($code), 0, 64);
		$this->name = substr(trim($name), 0, 191);
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getCode(): string
	{
		return $this->code;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = substr(trim($name), 0, 191);

		return $this;
	}

	/** @return list<string> */
	public function getCountriesJson(): array
	{
		return $this->countriesJson;
	}

	/** @param list<string> $countries */
	public function setCountriesJson(array $countries): self
	{
		$this->countriesJson = array_values(array_unique(array_filter(
			array_map(static fn (string $c): string => strtoupper(trim($c)), $countries),
			static fn (string $c): bool => '' !== $c,
		)));

		return $this;
	}

	/** @return array<string, list<string>> */
	public function getStatesJson(): array
	{
		return $this->statesJson;
	}

	/** @param array<string, list<string>> $states */
	public function setStatesJson(array $states): self
	{
		$normalized = [];
		foreach ($states as $country => $list) {
			$cc = strtoupper(trim($country));
			if ('' === $cc) {
				continue;
			}
			$normalized[$cc] = array_values(array_unique(array_filter(
				array_map(static fn (string $s): string => strtoupper(trim($s)), $list),
				static fn (string $s): bool => '' !== $s,
			)));
		}
		$this->statesJson = $normalized;

		return $this;
	}

	/** @return list<string> */
	public function getPostalPrefixesJson(): array
	{
		return $this->postalPrefixesJson;
	}

	/** @param list<string> $prefixes */
	public function setPostalPrefixesJson(array $prefixes): self
	{
		$this->postalPrefixesJson = array_values(array_unique(array_filter(
			array_map(static fn (string $p): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $p)), $prefixes),
			static fn (string $p): bool => '' !== $p,
		)));

		return $this;
	}

	public function isFallback(): bool
	{
		return $this->isFallback;
	}

	public function setIsFallback(bool $isFallback): self
	{
		$this->isFallback = $isFallback;

		return $this;
	}
}
