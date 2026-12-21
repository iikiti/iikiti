<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_rfqs')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_b2b_rfq_site_number', columns: ['site_id', 'rfq_number'])]
#[ORM\Index(name: 'idx_ecom_b2b_rfq_company_state', columns: ['site_id', 'company_id', 'state', 'created_at'])]
class B2bRfq
{
	public const string STATE_DRAFT = 'draft';
	public const string STATE_SUBMITTED = 'submitted';
	public const string STATE_UNDER_REVIEW = 'under_review';
	public const string STATE_QUOTED = 'quoted';
	public const string STATE_REVISION_REQUESTED = 'revision_requested';
	public const string STATE_ACCEPTED = 'accepted';
	public const string STATE_REJECTED = 'rejected';
	public const string STATE_EXPIRED = 'expired';
	public const string STATE_CONVERTED = 'converted';
	public const string STATE_CANCELLED = 'cancelled';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'rfq_number', type: Types::STRING, length: 64)]
	private string $rfqNumber;

	#[ORM\Column(name: 'company_id', type: Types::BIGINT)]
	private int $companyId;

	#[ORM\Column(name: 'requested_by_user_id', type: Types::BIGINT)]
	private int $requestedByUserId;

	#[ORM\Column(name: 'assigned_sales_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $assignedSalesUserId = null;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 32)]
	private string $state = self::STATE_DRAFT;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'subtotal_minor', type: Types::BIGINT)]
	private int $subtotalMinor = 0;

	#[ORM\Column(name: 'discount_minor', type: Types::BIGINT)]
	private int $discountMinor = 0;

	#[ORM\Column(name: 'tax_minor', type: Types::BIGINT)]
	private int $taxMinor = 0;

	#[ORM\Column(name: 'shipping_minor', type: Types::BIGINT)]
	private int $shippingMinor = 0;

	#[ORM\Column(name: 'total_minor', type: Types::BIGINT)]
	private int $totalMinor = 0;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'shipping_address_json', type: Types::JSON, nullable: true)]
	private ?array $shippingAddressJson = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'billing_address_json', type: Types::JSON, nullable: true)]
	private ?array $billingAddressJson = null;

	#[ORM\Column(name: 'po_number', type: Types::STRING, length: 100, nullable: true)]
	private ?string $poNumber = null;

	#[ORM\Column(name: 'buyer_notes', type: Types::TEXT, nullable: true)]
	private ?string $buyerNotes = null;

	#[ORM\Column(name: 'seller_notes', type: Types::TEXT, nullable: true)]
	private ?string $sellerNotes = null;

	#[ORM\Column(name: 'valid_until', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $validUntil = null;

	#[ORM\Column(name: 'converted_order_id', type: Types::BIGINT, nullable: true)]
	private ?int $convertedOrderId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $rfqNumber, int $companyId, int $requestedByUserId, string $currencyCode = 'USD')
	{
		$this->siteId = $siteId;
		$this->rfqNumber = trim($rfqNumber);
		$this->companyId = $companyId;
		$this->requestedByUserId = $requestedByUserId;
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

	public function getRfqNumber(): string
	{
		return $this->rfqNumber;
	}

	public function getCompanyId(): int
	{
		return $this->companyId;
	}

	public function getRequestedByUserId(): int
	{
		return $this->requestedByUserId;
	}

	public function getAssignedSalesUserId(): ?int
	{
		return $this->assignedSalesUserId;
	}

	public function setAssignedSalesUserId(?int $id): self
	{
		$this->assignedSalesUserId = $id;
		$this->touch();

		return $this;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = $state;
		$this->touch();

		return $this;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function getSubtotalMinor(): int
	{
		return $this->subtotalMinor;
	}

	public function getDiscountMinor(): int
	{
		return $this->discountMinor;
	}

	public function getTaxMinor(): int
	{
		return $this->taxMinor;
	}

	public function getShippingMinor(): int
	{
		return $this->shippingMinor;
	}

	public function getTotalMinor(): int
	{
		return $this->totalMinor;
	}

	public function setTotals(int $subtotalMinor, int $discountMinor, int $taxMinor, int $shippingMinor): self
	{
		$this->subtotalMinor = max(0, $subtotalMinor);
		$this->discountMinor = max(0, min($this->subtotalMinor, $discountMinor));
		$this->taxMinor = max(0, $taxMinor);
		$this->shippingMinor = max(0, $shippingMinor);
		$this->totalMinor = max(0, $this->subtotalMinor - $this->discountMinor + $this->taxMinor + $this->shippingMinor);
		$this->touch();

		return $this;
	}

	/** @return array<string, mixed>|null */
	public function getShippingAddressJson(): ?array
	{
		return $this->shippingAddressJson;
	}

	/** @param array<string, mixed>|null $address */
	public function setShippingAddressJson(?array $address): self
	{
		$this->shippingAddressJson = $address;
		$this->touch();

		return $this;
	}

	/** @return array<string, mixed>|null */
	public function getBillingAddressJson(): ?array
	{
		return $this->billingAddressJson;
	}

	/** @param array<string, mixed>|null $address */
	public function setBillingAddressJson(?array $address): self
	{
		$this->billingAddressJson = $address;
		$this->touch();

		return $this;
	}

	public function getPoNumber(): ?string
	{
		return $this->poNumber;
	}

	public function setPoNumber(?string $poNumber): self
	{
		$this->poNumber = null !== $poNumber && '' !== trim($poNumber) ? substr(trim($poNumber), 0, 100) : null;
		$this->touch();

		return $this;
	}

	public function getBuyerNotes(): ?string
	{
		return $this->buyerNotes;
	}

	public function setBuyerNotes(?string $notes): self
	{
		$this->buyerNotes = null !== $notes && '' !== trim($notes) ? trim($notes) : null;
		$this->touch();

		return $this;
	}

	public function getSellerNotes(): ?string
	{
		return $this->sellerNotes;
	}

	public function setSellerNotes(?string $notes): self
	{
		$this->sellerNotes = null !== $notes && '' !== trim($notes) ? trim($notes) : null;
		$this->touch();

		return $this;
	}

	public function getValidUntil(): ?\DateTimeImmutable
	{
		return $this->validUntil;
	}

	public function setValidUntil(?\DateTimeImmutable $validUntil): self
	{
		$this->validUntil = $validUntil;
		$this->touch();

		return $this;
	}

	public function isExpiredAt(\DateTimeImmutable $now): bool
	{
		return null !== $this->validUntil && $this->validUntil < $now;
	}

	public function getConvertedOrderId(): ?int
	{
		return $this->convertedOrderId;
	}

	public function setConvertedOrderId(?int $orderId): self
	{
		$this->convertedOrderId = $orderId;
		$this->touch();

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}

	/** @return array<string, mixed> */
	public function toArray(bool $isSellerView = false): array
	{
		$data = [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'rfqNumber' => $this->rfqNumber,
			'companyId' => $this->companyId,
			'requestedByUserId' => $this->requestedByUserId,
			'state' => $this->state,
			'currencyCode' => $this->currencyCode,
			'subtotalMinor' => $this->subtotalMinor,
			'discountMinor' => $this->discountMinor,
			'taxMinor' => $this->taxMinor,
			'shippingMinor' => $this->shippingMinor,
			'totalMinor' => $this->totalMinor,
			'shippingAddress' => $this->shippingAddressJson,
			'billingAddress' => $this->billingAddressJson,
			'poNumber' => $this->poNumber,
			'buyerNotes' => $this->buyerNotes,
			'validUntil' => $this->validUntil?->format(\DateTimeInterface::ATOM),
			'convertedOrderId' => $this->convertedOrderId,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
		if ($isSellerView) {
			$data['assignedSalesUserId'] = $this->assignedSalesUserId;
			$data['sellerNotes'] = $this->sellerNotes;
		}

		return $data;
	}
}
