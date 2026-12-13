<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_abandoned_cart_recoveries')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_ac_rec_site_cart', columns: ['site_id', 'cart_id'])]
#[ORM\Index(name: 'idx_ecom_ac_due', columns: ['status', 'next_send_at'])]
#[ORM\Index(name: 'idx_ecom_ac_site_email', columns: ['site_id', 'email_hash'])]
class AbandonedCartRecovery
{
	public const STATUS_PENDING = 'pending';
	public const STATUS_IN_PROGRESS = 'in_progress';
	public const STATUS_RECOVERED = 'recovered';
	public const STATUS_UNSUBSCRIBED = 'unsubscribed';
	public const STATUS_EXPIRED = 'expired';
	public const STATUS_SUPPRESSED = 'suppressed';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'cart_id', type: Types::BIGINT)]
	private int $cartId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId = null;

	#[ORM\Column(name: 'customer_email', type: Types::STRING, length: 191)]
	private string $customerEmail;

	#[ORM\Column(name: 'email_hash', type: Types::STRING, length: 64)]
	private string $emailHash;

	#[ORM\Column(name: 'recovery_token_hash', type: Types::STRING, length: 64, unique: true)]
	private string $recoveryTokenHash;

	#[ORM\Column(name: 'unsubscribe_token_hash', type: Types::STRING, length: 64, unique: true)]
	private string $unsubscribeTokenHash;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $status = self::STATUS_PENDING;

	#[ORM\Column(name: 'last_step_sent', type: Types::SMALLINT)]
	private int $lastStepSent = 0;

	#[ORM\Column(name: 'consent_granted', type: Types::BOOLEAN)]
	private bool $consentGranted = false;

	#[ORM\Column(name: 'consent_recorded_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $consentRecordedAt = null;

	#[ORM\Column(name: 'generated_coupon_code', type: Types::STRING, length: 64, nullable: true)]
	private ?string $generatedCouponCode = null;

	#[ORM\Column(name: 'recovered_order_id', type: Types::BIGINT, nullable: true)]
	private ?int $recoveredOrderId = null;

	#[ORM\Column(name: 'next_send_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $nextSendAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		int $cartId,
		string $customerEmail,
		string $emailHash,
		string $recoveryTokenHash,
		string $unsubscribeTokenHash,
		?int $userId = null,
	) {
		$this->siteId = $siteId;
		$this->cartId = $cartId;
		$this->customerEmail = strtolower(trim($customerEmail));
		$this->emailHash = $emailHash;
		$this->recoveryTokenHash = $recoveryTokenHash;
		$this->unsubscribeTokenHash = $unsubscribeTokenHash;
		$this->userId = $userId;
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

	public function getCartId(): int
	{
		return $this->cartId;
	}

	public function getUserId(): ?int
	{
		return $this->userId;
	}

	public function getCustomerEmail(): string
	{
		return $this->customerEmail;
	}

	public function getEmailHash(): string
	{
		return $this->emailHash;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		$this->status = $status;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function rotateTokenHashes(string $recoveryTokenHash, string $unsubscribeTokenHash): self
	{
		$this->recoveryTokenHash = $recoveryTokenHash;
		$this->unsubscribeTokenHash = $unsubscribeTokenHash;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getLastStepSent(): int
	{
		return $this->lastStepSent;
	}

	public function setLastStepSent(int $step): self
	{
		$this->lastStepSent = $step;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isConsentGranted(): bool
	{
		return $this->consentGranted;
	}

	public function grantConsent(?\DateTimeImmutable $at = null): self
	{
		$this->consentGranted = true;
		$this->consentRecordedAt = $at ?? new \DateTimeImmutable();
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getGeneratedCouponCode(): ?string
	{
		return $this->generatedCouponCode;
	}

	public function setGeneratedCouponCode(?string $code): self
	{
		$this->generatedCouponCode = $code;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getRecoveredOrderId(): ?int
	{
		return $this->recoveredOrderId;
	}

	public function markRecovered(int $orderId): self
	{
		$this->status = self::STATUS_RECOVERED;
		$this->recoveredOrderId = $orderId;
		$this->nextSendAt = null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getNextSendAt(): ?\DateTimeImmutable
	{
		return $this->nextSendAt;
	}

	public function setNextSendAt(?\DateTimeImmutable $nextSendAt): self
	{
		$this->nextSendAt = $nextSendAt;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}
}
