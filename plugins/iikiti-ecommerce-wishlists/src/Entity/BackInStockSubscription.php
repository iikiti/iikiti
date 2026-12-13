<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_back_in_stock_subscriptions')]
#[ORM\Index(name: 'idx_ecom_bis_lookup', columns: ['site_id', 'variant_id', 'status'])]
class BackInStockSubscription
{
	public const STATUS_ACTIVE = 'active';
	public const STATUS_NOTIFIED = 'notified';
	public const STATUS_UNSUBSCRIBED = 'unsubscribed';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'variant_id', type: Types::BIGINT)]
	private int $variantId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId;

	#[ORM\Column(name: 'customer_email', type: Types::STRING, length: 191)]
	private string $customerEmail;

	#[ORM\Column(name: 'email_hash', type: Types::STRING, length: 64)]
	private string $emailHash;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'consent_granted', type: Types::BOOLEAN)]
	private bool $consentGranted;

	#[ORM\Column(name: 'unsubscribe_token_hash', type: Types::STRING, length: 64, unique: true)]
	private string $unsubscribeTokenHash;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'notified_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $notifiedAt = null;

	public function __construct(
		int $siteId,
		int $variantId,
		string $customerEmail,
		string $emailHash,
		string $unsubscribeTokenHash,
		bool $consentGranted = true,
		?int $userId = null,
	) {
		$this->siteId = $siteId;
		$this->variantId = $variantId;
		$this->customerEmail = strtolower(trim($customerEmail));
		$this->emailHash = $emailHash;
		$this->unsubscribeTokenHash = $unsubscribeTokenHash;
		$this->consentGranted = $consentGranted;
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

	public function getVariantId(): int
	{
		return $this->variantId;
	}

	public function getCustomerEmail(): string
	{
		return $this->customerEmail;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function markNotified(): self
	{
		$this->status = self::STATUS_NOTIFIED;
		$this->notifiedAt = new \DateTimeImmutable();

		return $this;
	}

	public function markUnsubscribed(): self
	{
		$this->status = self::STATUS_UNSUBSCRIBED;

		return $this;
	}
}
