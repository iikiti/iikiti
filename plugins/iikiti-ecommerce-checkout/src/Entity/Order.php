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
}
