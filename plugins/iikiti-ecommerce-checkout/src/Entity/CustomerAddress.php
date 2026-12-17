<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_customer_addresses')]
#[ORM\Index(name: 'idx_ecom_addr_site_user', columns: ['site_id', 'user_id'])]
class CustomerAddress
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: 'bigint')]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: 'bigint')]
	private int $siteId;

	#[ORM\Column(name: 'user_id', type: 'bigint')]
	private int $userId;

	#[ORM\Column(length: 64, nullable: true)]
	private ?string $label = null;

	#[ORM\Column(name: 'recipient_name', length: 191)]
	private string $recipientName;

	#[ORM\Column(length: 191, nullable: true)]
	private ?string $company = null;

	#[ORM\Column(length: 191)]
	private string $line1;

	#[ORM\Column(length: 191, nullable: true)]
	private ?string $line2 = null;

	#[ORM\Column(length: 128)]
	private string $city;

	#[ORM\Column(length: 128, nullable: true)]
	private ?string $region = null;

	#[ORM\Column(name: 'postal_code', length: 32)]
	private string $postalCode;

	#[ORM\Column(name: 'country_code', length: 2)]
	private string $countryCode;

	#[ORM\Column(length: 32, nullable: true)]
	private ?string $phone = null;

	#[ORM\Column(name: 'is_default_shipping', type: 'boolean')]
	private bool $isDefaultShipping = false;

	#[ORM\Column(name: 'is_default_billing', type: 'boolean')]
	private bool $isDefaultBilling = false;

	#[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		int $userId,
		string $recipientName,
		string $line1,
		string $city,
		string $postalCode,
		string $countryCode,
	) {
		$this->siteId = $siteId;
		$this->userId = $userId;
		$this->recipientName = $recipientName;
		$this->line1 = $line1;
		$this->city = $city;
		$this->postalCode = $postalCode;
		$this->countryCode = strtoupper($countryCode);
		$now = new \DateTimeImmutable();
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getLabel(): ?string
	{
		return $this->label;
	}

	public function setLabel(?string $label): self
	{
		$this->label = $label;
		$this->touch();

		return $this;
	}

	public function getRecipientName(): string
	{
		return $this->recipientName;
	}

	public function setRecipientName(string $recipientName): self
	{
		$this->recipientName = $recipientName;
		$this->touch();

		return $this;
	}

	public function getCompany(): ?string
	{
		return $this->company;
	}

	public function setCompany(?string $company): self
	{
		$this->company = $company;
		$this->touch();

		return $this;
	}

	public function getLine1(): string
	{
		return $this->line1;
	}

	public function setLine1(string $line1): self
	{
		$this->line1 = $line1;
		$this->touch();

		return $this;
	}

	public function getLine2(): ?string
	{
		return $this->line2;
	}

	public function setLine2(?string $line2): self
	{
		$this->line2 = $line2;
		$this->touch();

		return $this;
	}

	public function getCity(): string
	{
		return $this->city;
	}

	public function setCity(string $city): self
	{
		$this->city = $city;
		$this->touch();

		return $this;
	}

	public function getRegion(): ?string
	{
		return $this->region;
	}

	public function setRegion(?string $region): self
	{
		$this->region = $region;
		$this->touch();

		return $this;
	}

	public function getPostalCode(): string
	{
		return $this->postalCode;
	}

	public function setPostalCode(string $postalCode): self
	{
		$this->postalCode = $postalCode;
		$this->touch();

		return $this;
	}

	public function getCountryCode(): string
	{
		return $this->countryCode;
	}

	public function setCountryCode(string $countryCode): self
	{
		$this->countryCode = strtoupper($countryCode);
		$this->touch();

		return $this;
	}

	public function getPhone(): ?string
	{
		return $this->phone;
	}

	public function setPhone(?string $phone): self
	{
		$this->phone = $phone;
		$this->touch();

		return $this;
	}

	public function isDefaultShipping(): bool
	{
		return $this->isDefaultShipping;
	}

	public function setIsDefaultShipping(bool $isDefaultShipping): self
	{
		$this->isDefaultShipping = $isDefaultShipping;
		$this->touch();

		return $this;
	}

	public function isDefaultBilling(): bool
	{
		return $this->isDefaultBilling;
	}

	public function setIsDefaultBilling(bool $isDefaultBilling): self
	{
		$this->isDefaultBilling = $isDefaultBilling;
		$this->touch();

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'label' => $this->label,
			'recipientName' => $this->recipientName,
			'company' => $this->company,
			'line1' => $this->line1,
			'line2' => $this->line2,
			'city' => $this->city,
			'region' => $this->region,
			'postalCode' => $this->postalCode,
			'countryCode' => $this->countryCode,
			'phone' => $this->phone,
			'isDefaultShipping' => $this->isDefaultShipping,
			'isDefaultBilling' => $this->isDefaultBilling,
		];
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}
}
