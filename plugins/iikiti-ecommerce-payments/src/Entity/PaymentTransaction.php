<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\EcommerceCore\Money\Money;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_payment_transactions')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_payment_idempotency', columns: ['site_id', 'idempotency_key'])]
#[ORM\Index(name: 'idx_ecom_payment_order', columns: ['site_id', 'order_id'])]
class PaymentTransaction
{
	public const STATE_PENDING = 'pending';
	public const STATE_AUTHORIZED = 'authorized';
	public const STATE_CAPTURED = 'captured';
	public const STATE_PARTIALLY_REFUNDED = 'partially_refunded';
	public const STATE_REFUNDED = 'refunded';
	public const STATE_VOIDED = 'voided';
	public const STATE_FAILED = 'failed';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	/** Scalar order_id to preserve acyclic DAG (no ORM association to Checkout\Entity\Order). */
	#[ORM\Column(name: 'order_id', type: Types::BIGINT)]
	private int $orderId;

	#[ORM\Column(name: 'gateway_code', type: Types::STRING, length: 64)]
	private string $gatewayCode;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)]
	private string $idempotencyKey;

	#[ORM\Column(name: 'amount_minor', type: Types::BIGINT)]
	private int $amountMinor;

	#[ORM\Column(name: 'refunded_minor', type: Types::BIGINT)]
	private int $refundedMinor = 0;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 32)]
	private string $state = self::STATE_PENDING;

	#[ORM\Column(name: 'gateway_reference', type: Types::STRING, length: 191, nullable: true)]
	private ?string $gatewayReference = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $siteId, int $orderId, string $gatewayCode, string $idempotencyKey, Money $amount)
	{
		$this->siteId = $siteId;
		$this->orderId = $orderId;
		$this->gatewayCode = trim($gatewayCode);
		$this->idempotencyKey = trim($idempotencyKey);
		$this->amountMinor = $amount->amountMinor;
		$this->currencyCode = $amount->currencyCode;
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

	public function getOrderId(): int
	{
		return $this->orderId;
	}

	public function getGatewayCode(): string
	{
		return $this->gatewayCode;
	}

	public function getIdempotencyKey(): string
	{
		return $this->idempotencyKey;
	}

	public function getAmount(): Money
	{
		return new Money($this->amountMinor, $this->currencyCode);
	}

	public function getRefundedMinor(): int
	{
		return $this->refundedMinor;
	}

	public function getRemainingRefundableMinor(): int
	{
		return max(0, $this->amountMinor - $this->refundedMinor);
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

	public function getGatewayReference(): ?string
	{
		return $this->gatewayReference;
	}

	public function setGatewayReference(?string $reference): self
	{
		$this->gatewayReference = $reference;

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
