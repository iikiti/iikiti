<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_carts')]
#[ORM\Index(name: 'idx_ecom_cart_site_user', columns: ['site_id', 'user_id'])]
class Cart
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId = null;

	#[ORM\Column(name: 'guest_token_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $guestTokenHash = null;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'applied_coupon_code', type: Types::STRING, length: 64, nullable: true)]
	private ?string $appliedCouponCode = null;

	#[ORM\Column(name: 'customer_email', type: Types::STRING, length: 191, nullable: true)]
	private ?string $customerEmail = null;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	#[ORM\Column(name: 'fulfillment_mode', type: Types::STRING, length: 16)]
	private string $fulfillmentMode = 'shipping';

	#[ORM\Column(name: 'shipping_method_code', type: Types::STRING, length: 64, nullable: true)]
	private ?string $shippingMethodCode = null;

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

	public function __construct(int $siteId, string $currencyCode = 'USD', ?int $userId = null, ?string $guestTokenHash = null)
	{
		$this->siteId = $siteId;
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->userId = $userId;
		$this->guestTokenHash = $guestTokenHash;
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

	public function getUserId(): ?int
	{
		return $this->userId;
	}

	public function setUserId(?int $userId): self
	{
		$this->userId = $userId;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getGuestTokenHash(): ?string
	{
		return $this->guestTokenHash;
	}

	public function setGuestTokenHash(?string $hash): self
	{
		$this->guestTokenHash = $hash;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function getAppliedCouponCode(): ?string
	{
		return $this->appliedCouponCode;
	}

	public function setAppliedCouponCode(?string $code): self
	{
		$this->appliedCouponCode = null !== $code ? strtoupper(trim($code)) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getCustomerEmail(): ?string
	{
		return $this->customerEmail;
	}

	public function setCustomerEmail(?string $email): self
	{
		$this->customerEmail = null !== $email && '' !== trim($email) ? strtolower(trim($email)) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function getFulfillmentMode(): string
	{
		return $this->fulfillmentMode;
	}

	public function setFulfillmentMode(string $mode): self
	{
		if (!in_array($mode, ['shipping', 'pickup'], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid fulfillment mode "%s".', $mode));
		}
		$this->fulfillmentMode = $mode;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getShippingMethodCode(): ?string
	{
		return $this->shippingMethodCode;
	}

	public function setShippingMethodCode(?string $code): self
	{
		$trimmed = null !== $code ? trim($code) : null;
		$this->shippingMethodCode = (null === $trimmed || '' === $trimmed) ? null : $trimmed;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getPickupLocationId(): ?int
	{
		return $this->pickupLocationId;
	}

	public function setPickupLocationId(?int $locationId): self
	{
		$this->pickupLocationId = null !== $locationId && $locationId > 0 ? $locationId : null;
		$this->updatedAt = new \DateTimeImmutable();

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
		$this->updatedAt = new \DateTimeImmutable();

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
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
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
}
