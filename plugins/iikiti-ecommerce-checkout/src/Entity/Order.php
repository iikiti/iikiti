<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\EcommerceCore\Money\Money;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_orders')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_order_site_number', columns: ['site_id', 'order_number'])]
#[ORM\Index(name: 'idx_ecom_order_site_state', columns: ['site_id', 'state', 'created_at'])]
class Order
{
	public const STATE_DRAFT = 'draft';
	public const STATE_AWAITING_PAYMENT = 'awaiting_payment';
	public const STATE_PAYMENT_FAILED = 'payment_failed';
	public const STATE_PAID = 'paid';
	public const STATE_PROCESSING = 'processing';
	public const STATE_PARTIALLY_SHIPPED = 'partially_shipped';
	public const STATE_SHIPPED = 'shipped';
	public const STATE_COMPLETED = 'completed';
	public const STATE_CANCELLED = 'cancelled';
	public const STATE_REFUNDED = 'refunded';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	/** References object_identity(id) ON DELETE SET NULL for authenticated users. */
	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId = null;

	#[ORM\Column(name: 'order_number', type: Types::STRING, length: 64)]
	private string $orderNumber;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 32)]
	private string $state = self::STATE_DRAFT;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode;

	#[ORM\Column(name: 'total_minor', type: Types::BIGINT)]
	private int $totalMinor;

	#[ORM\Column(name: 'customer_email', type: Types::STRING, length: 191)]
	private string $customerEmail;

	/** SHA-256 hash of high-entropy guest order access token (never authorize by orderNumber alone). */
	#[ORM\Column(name: 'guest_access_token_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $guestAccessTokenHash = null;

	#[ORM\Column(name: 'guest_access_token_expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $guestAccessTokenExpiresAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'fulfillment_mode', type: Types::STRING, length: 16)]
	private string $fulfillmentMode = 'shipping';

	#[ORM\Column(name: 'sales_channel', type: Types::STRING, length: 16)]
	private string $salesChannel = 'online';

	#[ORM\Column(name: 'shipping_method_code', type: Types::STRING, length: 64, nullable: true)]
	private ?string $shippingMethodCode = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'shipping_address_json', type: Types::JSON, nullable: true)]
	private ?array $shippingAddressJson = null;

	#[ORM\Column(name: 'pickup_location_id', type: Types::BIGINT, nullable: true)]
	private ?int $pickupLocationId = null;

	#[ORM\Column(name: 'pickup_window_start', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $pickupWindowStart = null;

	#[ORM\Column(name: 'pickup_window_end', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $pickupWindowEnd = null;

	#[ORM\Column(name: 'customer_vat_id', type: Types::STRING, length: 32, nullable: true)]
	private ?string $customerVatId = null;

	#[ORM\Column(name: 'vat_reverse_charge', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $vatReverseCharge = false;

	#[ORM\Column(name: 'tax_calculation_ref', type: Types::STRING, length: 191, nullable: true)]
	private ?string $taxCalculationRef = null;

	#[ORM\Column(name: 'tax_provider_code', type: Types::STRING, length: 64, nullable: true)]
	private ?string $taxProviderCode = null;

	#[ORM\Column(name: 'paid_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $paidAt = null;

	public function __construct(int $siteId, string $orderNumber, string $customerEmail, Money $total, ?int $userId = null)
	{
		$this->siteId = $siteId;
		$this->orderNumber = trim($orderNumber);
		$this->customerEmail = strtolower(trim($customerEmail));
		$this->currencyCode = $total->currencyCode;
		$this->totalMinor = $total->amountMinor;
		$this->userId = $userId;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getUserId(): ?int
	{
		return $this->userId;
	}

	public function getOrderNumber(): string
	{
		return $this->orderNumber;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = $state;

		return $this;
	}

	public function getTotal(): Money
	{
		return new Money($this->totalMinor, $this->currencyCode);
	}

	public function getCustomerEmail(): string
	{
		return $this->customerEmail;
	}

	public function getGuestAccessTokenHash(): ?string
	{
		return $this->guestAccessTokenHash;
	}

	public function setGuestAccessTokenHash(?string $hash, ?\DateTimeImmutable $expiresAt = null): self
	{
		$this->guestAccessTokenHash = $hash;
		$this->guestAccessTokenExpiresAt = $expiresAt;

		return $this;
	}

	public function getGuestAccessTokenExpiresAt(): ?\DateTimeImmutable
	{
		return $this->guestAccessTokenExpiresAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getFulfillmentMode(): string
	{
		return $this->fulfillmentMode;
	}

	public function setFulfillmentMode(string $mode): self
	{
		$this->fulfillmentMode = $mode;

		return $this;
	}

	public function getSalesChannel(): string
	{
		return $this->salesChannel;
	}

	public function setSalesChannel(string $channel): self
	{
		$this->salesChannel = $channel;

		return $this;
	}

	public function getShippingMethodCode(): ?string
	{
		return $this->shippingMethodCode;
	}

	public function setShippingMethodCode(?string $code): self
	{
		$this->shippingMethodCode = $code;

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

		return $this;
	}

	public function getPickupLocationId(): ?int
	{
		return $this->pickupLocationId;
	}

	public function setPickupLocationId(?int $locationId): self
	{
		$this->pickupLocationId = $locationId;

		return $this;
	}

	public function getPickupWindowStart(): ?\DateTimeImmutable
	{
		return $this->pickupWindowStart;
	}

	public function getPickupWindowEnd(): ?\DateTimeImmutable
	{
		return $this->pickupWindowEnd;
	}

	public function setPickupWindow(?\DateTimeImmutable $start, ?\DateTimeImmutable $end): self
	{
		$this->pickupWindowStart = $start;
		$this->pickupWindowEnd = $end;

		return $this;
	}

	public function getCustomerVatId(): ?string
	{
		return $this->customerVatId;
	}

	public function setCustomerVatId(?string $vatId): self
	{
		$normalized = null !== $vatId ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($vatId))) : null;
		$this->customerVatId = (null === $normalized || '' === $normalized) ? null : substr($normalized, 0, 32);

		return $this;
	}

	public function isVatReverseCharge(): bool
	{
		return $this->vatReverseCharge;
	}

	public function setVatReverseCharge(bool $reverseCharge): self
	{
		$this->vatReverseCharge = $reverseCharge;

		return $this;
	}

	public function getTaxCalculationRef(): ?string
	{
		return $this->taxCalculationRef;
	}

	public function setTaxCalculationRef(?string $ref): self
	{
		$trimmed = null !== $ref ? trim($ref) : null;
		$this->taxCalculationRef = (null === $trimmed || '' === $trimmed) ? null : substr($trimmed, 0, 191);

		return $this;
	}

	public function getTaxProviderCode(): ?string
	{
		return $this->taxProviderCode;
	}

	public function setTaxProviderCode(?string $code): self
	{
		$trimmed = null !== $code ? trim($code) : null;
		$this->taxProviderCode = (null === $trimmed || '' === $trimmed) ? null : substr($trimmed, 0, 64);

		return $this;
	}

	public function getPaidAt(): ?\DateTimeImmutable
	{
		return $this->paidAt;
	}

	public function setPaidAt(?\DateTimeImmutable $paidAt): self
	{
		$this->paidAt = $paidAt;

		return $this;
	}
}
