<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_companies')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_b2b_company_site_code', columns: ['site_id', 'code'])]
#[ORM\Index(name: 'idx_ecom_b2b_company_site_status', columns: ['site_id', 'status'])]
class B2bCompany
{
	public const string STATUS_ACTIVE = 'active';
	public const string STATUS_SUSPENDED = 'suspended';
	public const string STATUS_PENDING_REVIEW = 'pending_review';

	public const array ALLOWED_PAYMENT_TERMS = [0, 15, 30, 45, 60, 90];

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 191)]
	private string $name;

	#[ORM\Column(name: 'legal_name', type: Types::STRING, length: 191, nullable: true)]
	private ?string $legalName = null;

	#[ORM\Column(name: 'code', type: Types::STRING, length: 64)]
	private string $code;

	#[ORM\Column(name: 'tax_id', type: Types::STRING, length: 64, nullable: true)]
	private ?string $taxId = null;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'account_type_id', type: Types::BIGINT, nullable: true)]
	private ?int $accountTypeId = null;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'payment_terms_days', type: Types::INTEGER)]
	private int $paymentTermsDays = 30;

	#[ORM\Column(name: 'net_terms_enabled', type: Types::BOOLEAN)]
	private bool $netTermsEnabled = false;

	#[ORM\Column(name: 'po_required', type: Types::BOOLEAN)]
	private bool $poRequired = false;

	#[ORM\Column(name: 'credit_limit_minor', type: Types::BIGINT)]
	private int $creditLimitMinor = 0;

	#[ORM\Column(name: 'credit_used_minor', type: Types::BIGINT)]
	private int $creditUsedMinor = 0;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'default_billing_address_json', type: Types::JSON, nullable: true)]
	private ?array $defaultBillingAddressJson = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'default_shipping_address_json', type: Types::JSON, nullable: true)]
	private ?array $defaultShippingAddressJson = null;

	#[ORM\Column(name: 'billing_email', type: Types::STRING, length: 191, nullable: true)]
	private ?string $billingEmail = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $name, string $code, string $currencyCode = 'USD')
	{
		$normalizedCode = strtolower(trim($code));
		if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $normalizedCode)) {
			throw new \InvalidArgumentException('Company code must match ^[a-z0-9][a-z0-9_-]{1,63}$.');
		}
		$this->siteId = $siteId;
		$this->setName($name);
		$this->code = $normalizedCode;
		$this->currencyCode = strtoupper(trim($currencyCode));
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

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = substr(trim($name), 0, 191);
		$this->touch();

		return $this;
	}

	public function getLegalName(): ?string
	{
		return $this->legalName;
	}

	public function setLegalName(?string $legalName): self
	{
		$this->legalName = null !== $legalName && '' !== trim($legalName) ? substr(trim($legalName), 0, 191) : null;
		$this->touch();

		return $this;
	}

	public function getCode(): string
	{
		return $this->code;
	}

	public function getTaxId(): ?string
	{
		return $this->taxId;
	}

	public function setTaxId(?string $taxId): self
	{
		$this->taxId = null !== $taxId && '' !== trim($taxId) ? substr(trim($taxId), 0, 64) : null;
		$this->touch();

		return $this;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		if (!in_array($status, [self::STATUS_ACTIVE, self::STATUS_SUSPENDED, self::STATUS_PENDING_REVIEW], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid company status "%s".', $status));
		}
		$this->status = $status;
		$this->touch();

		return $this;
	}

	public function isActive(): bool
	{
		return self::STATUS_ACTIVE === $this->status;
	}

	public function getAccountTypeId(): ?int
	{
		return $this->accountTypeId;
	}

	public function setAccountTypeId(?int $accountTypeId): self
	{
		$this->accountTypeId = null !== $accountTypeId && $accountTypeId > 0 ? $accountTypeId : null;
		$this->touch();

		return $this;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function setCurrencyCode(string $currencyCode): self
	{
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->touch();

		return $this;
	}

	public function getPaymentTermsDays(): int
	{
		return $this->paymentTermsDays;
	}

	public function setPaymentTermsDays(int $days): self
	{
		if (!in_array($days, self::ALLOWED_PAYMENT_TERMS, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid payment_terms_days %d.', $days));
		}
		$this->paymentTermsDays = $days;
		$this->touch();

		return $this;
	}

	public function isNetTermsEnabled(): bool
	{
		return $this->netTermsEnabled;
	}

	public function setNetTermsEnabled(bool $enabled): self
	{
		$this->netTermsEnabled = $enabled;
		$this->touch();

		return $this;
	}

	public function isPoRequired(): bool
	{
		return $this->poRequired;
	}

	public function setPoRequired(bool $required): self
	{
		$this->poRequired = $required;
		$this->touch();

		return $this;
	}

	public function getCreditLimitMinor(): int
	{
		return $this->creditLimitMinor;
	}

	public function setCreditLimitMinor(int $limitMinor): self
	{
		if ($limitMinor < 0) {
			throw new \InvalidArgumentException('credit_limit_minor must be >= 0.');
		}
		$this->creditLimitMinor = $limitMinor;
		$this->touch();

		return $this;
	}

	public function getCreditUsedMinor(): int
	{
		return $this->creditUsedMinor;
	}

	public function getCreditAvailableMinor(): int
	{
		return max(0, $this->creditLimitMinor - $this->creditUsedMinor);
	}

	/** @return array<string, mixed>|null */
	public function getDefaultBillingAddressJson(): ?array
	{
		return $this->defaultBillingAddressJson;
	}

	/** @param array<string, mixed>|null $address */
	public function setDefaultBillingAddressJson(?array $address): self
	{
		$this->defaultBillingAddressJson = $address;
		$this->touch();

		return $this;
	}

	/** @return array<string, mixed>|null */
	public function getDefaultShippingAddressJson(): ?array
	{
		return $this->defaultShippingAddressJson;
	}

	/** @param array<string, mixed>|null $address */
	public function setDefaultShippingAddressJson(?array $address): self
	{
		$this->defaultShippingAddressJson = $address;
		$this->touch();

		return $this;
	}

	public function getBillingEmail(): ?string
	{
		return $this->billingEmail;
	}

	public function setBillingEmail(?string $email): self
	{
		$this->billingEmail = null !== $email && '' !== trim($email) ? strtolower(trim($email)) : null;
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

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}

	/** @return array<string, mixed> */
	public function toArray(bool $includeSensitive = true): array
	{
		$data = [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'name' => $this->name,
			'legalName' => $this->legalName,
			'code' => $this->code,
			'status' => $this->status,
			'accountTypeId' => $this->accountTypeId,
			'currencyCode' => $this->currencyCode,
			'paymentTermsDays' => $this->paymentTermsDays,
			'netTermsEnabled' => $this->netTermsEnabled,
			'poRequired' => $this->poRequired,
			'creditLimitMinor' => $this->creditLimitMinor,
			'creditUsedMinor' => $this->creditUsedMinor,
			'creditAvailableMinor' => $this->getCreditAvailableMinor(),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
		if ($includeSensitive) {
			$data['taxId'] = $this->taxId;
			$data['billingEmail'] = $this->billingEmail;
			$data['defaultBillingAddress'] = $this->defaultBillingAddressJson;
			$data['defaultShippingAddress'] = $this->defaultShippingAddressJson;
		}

		return $data;
	}
}
