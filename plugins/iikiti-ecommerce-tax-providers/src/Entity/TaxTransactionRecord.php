<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_tax_transactions')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_tax_tx_site_order_prov', columns: ['site_id', 'order_id', 'provider_code'])]
#[ORM\Index(name: 'idx_ecom_tax_tx_site_state', columns: ['site_id', 'state', 'created_at'])]
class TaxTransactionRecord
{
	public const STATE_QUOTED = 'quoted';
	public const STATE_COMMITTED = 'committed';
	public const STATE_VOIDED = 'voided';
	public const STATE_PARTIALLY_REFUNDED = 'partially_refunded';
	public const STATE_REFUNDED = 'refunded';
	public const STATE_FAILED = 'failed';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT)]
	private int $orderId;

	#[ORM\Column(name: 'order_number', type: Types::STRING, length: 64)]
	private string $orderNumber;

	#[ORM\Column(name: 'provider_code', type: Types::STRING, length: 64)]
	private string $providerCode;

	#[ORM\Column(name: 'external_calculation_id', type: Types::STRING, length: 191, nullable: true)]
	private ?string $externalCalculationId = null;

	#[ORM\Column(name: 'external_transaction_id', type: Types::STRING, length: 191, nullable: true)]
	private ?string $externalTransactionId = null;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 32)]
	private string $state = self::STATE_QUOTED;

	#[ORM\Column(name: 'total_tax_minor', type: Types::BIGINT)]
	private int $totalTaxMinor = 0;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'vat_reverse_charge', type: Types::BOOLEAN)]
	private bool $vatReverseCharge = false;

	#[ORM\Column(name: 'customer_vat_id', type: Types::STRING, length: 32, nullable: true)]
	private ?string $customerVatId = null;

	#[ORM\Column(name: 'last_error', type: Types::STRING, length: 255, nullable: true)]
	private ?string $lastError = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, int $orderId, string $orderNumber, string $providerCode, string $currencyCode = 'USD')
	{
		$this->siteId = $siteId;
		$this->orderId = $orderId;
		$this->orderNumber = substr(trim($orderNumber), 0, 64);
		$this->providerCode = substr(strtolower(trim($providerCode)), 0, 64);
		$this->currencyCode = strtoupper(substr(trim($currencyCode), 0, 3));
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

	public function getOrderId(): int
	{
		return $this->orderId;
	}

	public function getOrderNumber(): string
	{
		return $this->orderNumber;
	}

	public function getProviderCode(): string
	{
		return $this->providerCode;
	}

	public function getExternalCalculationId(): ?string
	{
		return $this->externalCalculationId;
	}

	public function setExternalCalculationId(?string $id): self
	{
		$this->externalCalculationId = null !== $id && '' !== trim($id) ? substr(trim($id), 0, 191) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getExternalTransactionId(): ?string
	{
		return $this->externalTransactionId;
	}

	public function setExternalTransactionId(?string $id): self
	{
		$this->externalTransactionId = null !== $id && '' !== trim($id) ? substr(trim($id), 0, 191) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = substr(trim($state), 0, 32);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getTotalTaxMinor(): int
	{
		return $this->totalTaxMinor;
	}

	public function setTotalTaxMinor(int $minor): self
	{
		$this->totalTaxMinor = max(0, $minor);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function isVatReverseCharge(): bool
	{
		return $this->vatReverseCharge;
	}

	public function setVatReverseCharge(bool $reverseCharge): self
	{
		$this->vatReverseCharge = $reverseCharge;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getCustomerVatId(): ?string
	{
		return $this->customerVatId;
	}

	public function setCustomerVatId(?string $vatId): self
	{
		$this->customerVatId = null !== $vatId && '' !== trim($vatId) ? substr(strtoupper(trim($vatId)), 0, 32) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getLastError(): ?string
	{
		return $this->lastError;
	}

	public function setLastError(?string $error): self
	{
		if (null === $error || '' === trim($error)) {
			$this->lastError = null;
		} else {
			$clean = (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', trim($error));
			$this->lastError = mb_substr($clean, 0, 255);
		}
		$this->updatedAt = new \DateTimeImmutable();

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
}
