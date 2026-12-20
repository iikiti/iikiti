<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_carrier_configs')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_carrier_cfg_site_code', columns: ['site_id', 'carrier_code'])]
class CarrierConfig
{
	public const ENV_SANDBOX = 'sandbox';
	public const ENV_PRODUCTION = 'production';

	public const FALLBACK_GRACEFUL = 'graceful_fallback';
	public const FALLBACK_FAIL_CLOSED = 'fail_closed';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'carrier_code', type: Types::STRING, length: 64)]
	private string $carrierCode;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = false;

	#[ORM\Column(name: 'environment', type: Types::STRING, length: 16)]
	private string $environment = self::ENV_SANDBOX;

	#[ORM\Column(name: 'fallback_policy', type: Types::STRING, length: 32)]
	private string $fallbackPolicy = self::FALLBACK_GRACEFUL;

	#[ORM\Column(name: 'default_label_format', type: Types::STRING, length: 8)]
	private string $defaultLabelFormat = 'pdf';

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'default_parcel_json', type: Types::JSON)]
	private array $defaultParcelJson = [];

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'origin_address_json', type: Types::JSON, nullable: true)]
	private ?array $originAddressJson = null;

	/** @var list<string> */
	#[ORM\Column(name: 'allowed_services_json', type: Types::JSON)]
	private array $allowedServicesJson = [];

	#[ORM\Column(name: 'rate_markup_minor', type: Types::INTEGER)]
	private int $rateMarkupMinor = 0;

	#[ORM\Column(name: 'rate_markup_bps', type: Types::INTEGER)]
	private int $rateMarkupBps = 0;

	#[ORM\Column(name: 'label_retention_days', type: Types::INTEGER)]
	private int $labelRetentionDays = 90;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $carrierCode)
	{
		$this->siteId = $siteId;
		$this->carrierCode = strtolower(substr(trim($carrierCode), 0, 64));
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

	public function getCarrierCode(): string
	{
		return $this->carrierCode;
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

	public function getFallbackPolicy(): string
	{
		return $this->fallbackPolicy;
	}

	public function setFallbackPolicy(string $policy): self
	{
		$this->fallbackPolicy = self::FALLBACK_FAIL_CLOSED === strtolower(trim($policy)) ? self::FALLBACK_FAIL_CLOSED : self::FALLBACK_GRACEFUL;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getDefaultLabelFormat(): string
	{
		return $this->defaultLabelFormat;
	}

	public function setDefaultLabelFormat(string $format): self
	{
		$clean = strtolower(trim($format));
		$this->defaultLabelFormat = in_array($clean, ['pdf', 'zpl', 'png'], true) ? $clean : 'pdf';
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	/** @return array<string, mixed> */
	public function getDefaultParcelJson(): array
	{
		return $this->defaultParcelJson;
	}

	/** @param array<string, mixed> $parcel */
	public function setDefaultParcelJson(array $parcel): self
	{
		$this->defaultParcelJson = $parcel;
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

	/** @return list<string> */
	public function getAllowedServicesJson(): array
	{
		return $this->allowedServicesJson;
	}

	/** @param list<string> $services */
	public function setAllowedServicesJson(array $services): self
	{
		$this->allowedServicesJson = array_values(array_filter(array_map('trim', $services), static fn (string $s): bool => '' !== $s));
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getRateMarkupMinor(): int
	{
		return $this->rateMarkupMinor;
	}

	public function setRateMarkupMinor(int $minor): self
	{
		$this->rateMarkupMinor = max(0, $minor);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getRateMarkupBps(): int
	{
		return $this->rateMarkupBps;
	}

	public function setRateMarkupBps(int $bps): self
	{
		$this->rateMarkupBps = max(0, min(10000, $bps));
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getLabelRetentionDays(): int
	{
		return $this->labelRetentionDays;
	}

	public function setLabelRetentionDays(int $days): self
	{
		$this->labelRetentionDays = max(1, min(3650, $days));
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}
}
