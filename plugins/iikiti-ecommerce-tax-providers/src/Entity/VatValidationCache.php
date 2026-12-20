<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_vat_validations')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_vat_val_site_cc_num', columns: ['site_id', 'country_code', 'vat_number'])]
class VatValidationCache
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'country_code', type: Types::STRING, length: 2)]
	private string $countryCode;

	#[ORM\Column(name: 'vat_number', type: Types::STRING, length: 32)]
	private string $vatNumber;

	#[ORM\Column(name: 'valid', type: Types::BOOLEAN)]
	private bool $valid;

	#[ORM\Column(name: 'trader_name', type: Types::STRING, length: 191, nullable: true)]
	private ?string $traderName = null;

	#[ORM\Column(name: 'trader_address', type: Types::TEXT, nullable: true)]
	private ?string $traderAddress = null;

	#[ORM\Column(name: 'source', type: Types::STRING, length: 32)]
	private string $source;

	#[ORM\Column(name: 'request_identifier', type: Types::STRING, length: 64, nullable: true)]
	private ?string $requestIdentifier = null;

	#[ORM\Column(name: 'validated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $validatedAt;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	public function __construct(
		int $siteId,
		string $countryCode,
		string $vatNumber,
		bool $valid,
		string $source,
		\DateTimeImmutable $validatedAt,
		\DateTimeImmutable $expiresAt,
	) {
		$this->siteId = $siteId;
		$this->countryCode = strtoupper(substr(trim($countryCode), 0, 2));
		$this->vatNumber = strtoupper(substr(trim($vatNumber), 0, 32));
		$this->valid = $valid;
		$this->source = substr(trim($source), 0, 32);
		$this->validatedAt = $validatedAt;
		$this->expiresAt = $expiresAt;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getCountryCode(): string
	{
		return $this->countryCode;
	}

	public function getVatNumber(): string
	{
		return $this->vatNumber;
	}

	public function isValid(): bool
	{
		return $this->valid;
	}

	public function getTraderName(): ?string
	{
		return $this->traderName;
	}

	public function setTraderName(?string $name): self
	{
		$this->traderName = null !== $name && '' !== trim($name) ? mb_substr(trim($name), 0, 191) : null;

		return $this;
	}

	public function getTraderAddress(): ?string
	{
		return $this->traderAddress;
	}

	public function setTraderAddress(?string $address): self
	{
		$this->traderAddress = null !== $address && '' !== trim($address) ? trim($address) : null;

		return $this;
	}

	public function getSource(): string
	{
		return $this->source;
	}

	public function getRequestIdentifier(): ?string
	{
		return $this->requestIdentifier;
	}

	public function setRequestIdentifier(?string $requestId): self
	{
		$this->requestIdentifier = null !== $requestId && '' !== trim($requestId) ? substr(trim($requestId), 0, 64) : null;

		return $this;
	}

	public function getValidatedAt(): \DateTimeImmutable
	{
		return $this->validatedAt;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function updateResult(bool $valid, string $source, ?string $traderName, ?string $traderAddress, ?string $requestIdentifier, \DateTimeImmutable $validatedAt, \DateTimeImmutable $expiresAt): self
	{
		$this->valid = $valid;
		$this->source = substr(trim($source), 0, 32);
		$this->setTraderName($traderName);
		$this->setTraderAddress($traderAddress);
		$this->setRequestIdentifier($requestIdentifier);
		$this->validatedAt = $validatedAt;
		$this->expiresAt = $expiresAt;

		return $this;
	}
}
