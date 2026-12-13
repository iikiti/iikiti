<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_abandoned_cart_sequences')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_ac_seq_site_step', columns: ['site_id', 'step_number'])]
class AbandonedCartSequence
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'step_number', type: Types::SMALLINT)]
	private int $stepNumber;

	#[ORM\Column(name: 'delay_minutes', type: Types::INTEGER)]
	private int $delayMinutes = 60;

	#[ORM\Column(name: 'sender_key', type: Types::STRING, length: 64)]
	private string $senderKey = 'ecommerce.abandoned_cart.reminder';

	#[ORM\Column(name: 'subject_override', type: Types::STRING, length: 191, nullable: true)]
	private ?string $subjectOverride = null;

	#[ORM\Column(name: 'coupon_promotion_id', type: Types::BIGINT, nullable: true)]
	private ?int $couponPromotionId = null;

	#[ORM\Column(name: 'coupon_expiry_hours', type: Types::INTEGER, nullable: true)]
	private ?int $couponExpiryHours = null;

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, int $stepNumber, int $delayMinutes = 60)
	{
		$this->siteId = $siteId;
		$this->stepNumber = max(1, $stepNumber);
		$this->delayMinutes = max(15, $delayMinutes);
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

	public function getStepNumber(): int
	{
		return $this->stepNumber;
	}

	public function getDelayMinutes(): int
	{
		return $this->delayMinutes;
	}

	public function setDelayMinutes(int $delayMinutes): self
	{
		$this->delayMinutes = max(15, $delayMinutes);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getSenderKey(): string
	{
		return $this->senderKey;
	}

	public function setSenderKey(string $senderKey): self
	{
		$this->senderKey = substr(trim($senderKey), 0, 64);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getSubjectOverride(): ?string
	{
		return $this->subjectOverride;
	}

	public function setSubjectOverride(?string $subjectOverride): self
	{
		$this->subjectOverride = null !== $subjectOverride && '' !== trim($subjectOverride) ? substr(trim($subjectOverride), 0, 191) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getCouponPromotionId(): ?int
	{
		return $this->couponPromotionId;
	}

	public function setCouponPromotionId(?int $couponPromotionId): self
	{
		$this->couponPromotionId = $couponPromotionId;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getCouponExpiryHours(): ?int
	{
		return $this->couponExpiryHours;
	}

	public function setCouponExpiryHours(?int $couponExpiryHours): self
	{
		$this->couponExpiryHours = null !== $couponExpiryHours ? max(1, $couponExpiryHours) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}
}
