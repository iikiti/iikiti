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
}
