<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_promotion_redemptions')]
#[ORM\Index(name: 'idx_ecom_redemption_coupon_customer', columns: ['coupon_id', 'customer_key'])]
class PromotionRedemption
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'coupon_id', type: Types::BIGINT)]
	private int $couponId;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT)]
	private int $orderId;

	#[ORM\Column(name: 'customer_key', type: Types::STRING, length: 128)]
	private string $customerKey;

	#[ORM\Column(name: 'customer_email_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $customerEmailHash;

	#[ORM\Column(name: 'enforce_single_use', type: Types::BOOLEAN)]
	private bool $enforceSingleUse = false;

	#[ORM\Column(name: 'redeemed_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $redeemedAt;

	public function __construct(
		int $siteId,
		int $couponId,
		int $orderId,
		string $customerKey,
		?string $customerEmailHash = null,
		bool $enforceSingleUse = false,
	) {
		$this->siteId = $siteId;
		$this->couponId = $couponId;
		$this->orderId = $orderId;
		$this->customerKey = substr($customerKey, 0, 128);
		$this->customerEmailHash = null !== $customerEmailHash ? substr($customerEmailHash, 0, 64) : null;
		$this->enforceSingleUse = $enforceSingleUse;
		$this->redeemedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getCouponId(): int
	{
		return $this->couponId;
	}

	public function getOrderId(): int
	{
		return $this->orderId;
	}

	public function getCustomerKey(): string
	{
		return $this->customerKey;
	}

	public function getCustomerEmailHash(): ?string
	{
		return $this->customerEmailHash;
	}

	public function isEnforceSingleUse(): bool
	{
		return $this->enforceSingleUse;
	}

	public function getRedeemedAt(): \DateTimeImmutable
	{
		return $this->redeemedAt;
	}
}
