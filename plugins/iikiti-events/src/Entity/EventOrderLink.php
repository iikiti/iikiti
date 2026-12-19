<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events_order_links')]
#[ORM\UniqueConstraint(name: 'uniq_evt_order_link_booking_purpose', columns: ['site_id', 'booking_id', 'payment_purpose'])]
#[ORM\Index(name: 'idx_evt_order_link_cart', columns: ['site_id', 'cart_id'])]
#[ORM\Index(name: 'idx_evt_order_link_order', columns: ['site_id', 'order_id'])]
class EventOrderLink
{
	public const string PURPOSE_FULL = 'full';
	public const string PURPOSE_DEPOSIT = 'deposit';
	public const string PURPOSE_BALANCE = 'balance';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'cart_id', type: Types::BIGINT)]
	private int $cartId;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT, nullable: true)]
	private ?int $orderId = null;

	#[ORM\Column(name: 'booking_id', type: Types::BIGINT)]
	private int $bookingId;

	#[ORM\Column(name: 'payment_purpose', type: Types::STRING, length: 16)]
	private string $paymentPurpose;

	#[ORM\Column(name: 'expected_variant_id', type: Types::BIGINT)]
	private int $expectedVariantId;

	#[ORM\Column(name: 'expected_quantity', type: Types::INTEGER)]
	private int $expectedQuantity = 1;

	#[ORM\Column(name: 'expected_amount_minor', type: Types::BIGINT)]
	private int $expectedAmountMinor = 0;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'linked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $linkedAt = null;

	public function __construct(
		int $siteId,
		int $cartId,
		int $bookingId,
		string $paymentPurpose,
		int $expectedVariantId,
		int $expectedQuantity = 1,
		int $expectedAmountMinor = 0,
	) {
		if (!in_array($paymentPurpose, [self::PURPOSE_FULL, self::PURPOSE_DEPOSIT, self::PURPOSE_BALANCE], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid payment purpose "%s".', $paymentPurpose));
		}
		$this->siteId = $siteId;
		$this->cartId = $cartId;
		$this->bookingId = $bookingId;
		$this->paymentPurpose = $paymentPurpose;
		$this->expectedVariantId = $expectedVariantId;
		$this->expectedQuantity = max(1, $expectedQuantity);
		$this->expectedAmountMinor = max(0, $expectedAmountMinor);
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

	public function getOrderId(): ?int
	{
		return $this->orderId;
	}

	public function linkOrder(int $orderId): self
	{
		$this->orderId = $orderId;
		$this->linkedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}

	public function getBookingId(): int
	{
		return $this->bookingId;
	}

	public function getPaymentPurpose(): string
	{
		return $this->paymentPurpose;
	}

	public function getExpectedVariantId(): int
	{
		return $this->expectedVariantId;
	}

	public function getExpectedQuantity(): int
	{
		return $this->expectedQuantity;
	}

	public function getExpectedAmountMinor(): int
	{
		return $this->expectedAmountMinor;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getLinkedAt(): ?\DateTimeImmutable
	{
		return $this->linkedAt;
	}
}
