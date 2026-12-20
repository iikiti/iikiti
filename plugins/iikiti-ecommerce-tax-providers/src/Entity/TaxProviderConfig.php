<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_tax_provider_configs')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_tax_prov_cfg_site', columns: ['site_id'])]
class TaxProviderConfig
{
	public const ENV_SANDBOX = 'sandbox';
	public const ENV_PRODUCTION = 'production';

	public const FALLBACK_FAIL_CLOSED = 'fail_closed';
	public const FALLBACK_LOCAL = 'fallback_local';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'provider_code', type: Types::STRING, length: 64)]
	private string $providerCode = 'none';

	#[ORM\Column(name: 'environment', type: Types::STRING, length: 16)]
	private string $environment = self::ENV_SANDBOX;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = false;

	#[ORM\Column(name: 'fallback_policy', type: Types::STRING, length: 32)]
	private string $fallbackPolicy = self::FALLBACK_FAIL_CLOSED;

	#[ORM\Column(name: 'commit_transactions', type: Types::BOOLEAN)]
	private bool $commitTransactions = true;

	#[ORM\Column(name: 'vat_validation_enabled', type: Types::BOOLEAN)]
	private bool $vatValidationEnabled = false;

	#[ORM\Column(name: 'vat_reverse_charge_enabled', type: Types::BOOLEAN)]
	private bool $vatReverseChargeEnabled = false;

	#[ORM\Column(name: 'seller_country_code', type: Types::STRING, length: 2, nullable: true)]
	private ?string $sellerCountryCode = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'origin_address_json', type: Types::JSON, nullable: true)]
	private ?array $originAddressJson = null;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'provider_options_json', type: Types::JSON)]
	private array $providerOptionsJson = [];

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId)
	{
		$this->siteId = $siteId;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getProviderCode(): string
	{
		return $this->providerCode;
	}

	public function setProviderCode(string $providerCode): self
	{
		$clean = strtolower(trim($providerCode));
		$this->providerCode = '' !== $clean ? substr($clean, 0, 64) : 'none';
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getEnvironment(): string
	{
		return $this->environment;
	}

	public function setEnvironment(string $environment): self
	{
		$this->environment = self::ENV_PRODUCTION === strtolower(trim($environment)) ? self::ENV_PRODUCTION : self::ENV_SANDBOX;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getFallbackPolicy(): string
	{
		return $this->fallbackPolicy;
	}

	public function setFallbackPolicy(string $policy): self
	{
		$this->fallbackPolicy = self::FALLBACK_LOCAL === strtolower(trim($policy)) ? self::FALLBACK_LOCAL : self::FALLBACK_FAIL_CLOSED;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function shouldCommitTransactions(): bool
	{
		return $this->commitTransactions;
	}

	public function setCommitTransactions(bool $commit): self
	{
		$this->commitTransactions = $commit;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isVatValidationEnabled(): bool
	{
		return $this->vatValidationEnabled;
	}

	public function setVatValidationEnabled(bool $enabled): self
	{
		$this->vatValidationEnabled = $enabled;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isVatReverseChargeEnabled(): bool
	{
		return $this->vatReverseChargeEnabled;
	}

	public function setVatReverseChargeEnabled(bool $enabled): self
	{
		$this->vatReverseChargeEnabled = $enabled;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getSellerCountryCode(): ?string
	{
		return $this->sellerCountryCode;
	}

	public function setSellerCountryCode(?string $countryCode): self
	{
		$clean = null !== $countryCode ? strtoupper(trim($countryCode)) : null;
		$this->sellerCountryCode = (null === $clean || '' === $clean) ? null : substr($clean, 0, 2);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	/** @return array<string, mixed>|null */
	public function getOriginAddressJson(): ?array
	{
		return $this->originAddressJson;
	}

	/** @param array<string, mixed>|null $address */
	public function setOriginAddressJson(?array $address): self
	{
		$this->originAddressJson = $address;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	/** @return array<string, mixed> */
	public function getProviderOptionsJson(): array
	{
		return $this->providerOptionsJson;
	}

	/** @param array<string, mixed> $options */
	public function setProviderOptionsJson(array $options): self
	{
		$this->providerOptionsJson = $options;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}
}
