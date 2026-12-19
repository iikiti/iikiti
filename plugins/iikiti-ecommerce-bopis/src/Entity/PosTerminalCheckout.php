<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_pos_terminal_checkouts')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_pos_chk_site_idem', columns: ['site_id', 'idempotency_key'])]
#[ORM\Index(name: 'idx_ecom_pos_chk_site_ext', columns: ['site_id', 'external_checkout_id'])]
class PosTerminalCheckout
{
	public const STATE_PENDING = 'pending';
	public const STATE_IN_PROGRESS = 'in_progress';
	public const STATE_SUCCEEDED = 'succeeded';
	public const STATE_FAILED = 'failed';
	public const STATE_CANCELLED = 'cancelled';

	public const TENDER_CARD_PRESENT = 'card_present';
	public const TENDER_CASH = 'cash';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'pos_session_id', type: Types::BIGINT)]
	private int $posSessionId;

	#[ORM\Column(name: 'terminal_id', type: Types::BIGINT)]
	private int $terminalId;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT, nullable: true)]
	private ?int $orderId = null;

	#[ORM\Column(name: 'payment_transaction_id', type: Types::BIGINT, nullable: true)]
	private ?int $paymentTransactionId = null;

	#[ORM\Column(name: 'driver_code', type: Types::STRING, length: 32)]
	private string $driverCode;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)]
	private string $idempotencyKey;

	#[ORM\Column(name: 'external_checkout_id', type: Types::STRING, length: 191, nullable: true)]
	private ?string $externalCheckoutId = null;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 24)]
	private string $state = self::STATE_PENDING;

	#[ORM\Column(name: 'amount_minor', type: Types::BIGINT)]
	private int $amountMinor;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode;

	#[ORM\Column(name: 'tender_type', type: Types::STRING, length: 24)]
	private string $tenderType;

	#[ORM\Column(name: 'cash_tendered_minor', type: Types::BIGINT, nullable: true)]
	private ?int $cashTenderedMinor = null;

	#[ORM\Column(name: 'cash_change_minor', type: Types::BIGINT, nullable: true)]
	private ?int $cashChangeMinor = null;

	#[ORM\Column(name: 'failure_reason', type: Types::TEXT, nullable: true)]
	private ?string $failureReason = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'completed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $completedAt = null;

	public function __construct(
		int $siteId,
		int $posSessionId,
		int $terminalId,
		string $driverCode,
		string $idempotencyKey,
		int $amountMinor,
		string $currencyCode,
		string $tenderType,
		?int $orderId = null,
		?int $paymentTransactionId = null,
	) {
		$this->siteId = $siteId;
		$this->posSessionId = $posSessionId;
		$this->terminalId = $terminalId;
		$this->driverCode = trim($driverCode);
		$this->idempotencyKey = trim($idempotencyKey);
		$this->amountMinor = $amountMinor;
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->tenderType = $tenderType;
		$this->orderId = $orderId;
		$this->paymentTransactionId = $paymentTransactionId;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getPosSessionId(): int
	{
		return (int) $this->posSessionId;
	}

	public function getTerminalId(): int
	{
		return (int) $this->terminalId;
	}

	public function getOrderId(): ?int
	{
		return null !== $this->orderId ? (int) $this->orderId : null;
	}

	public function setOrderId(?int $orderId): self
	{
		$this->orderId = $orderId;

		return $this;
	}

	public function getPaymentTransactionId(): ?int
	{
		return null !== $this->paymentTransactionId ? (int) $this->paymentTransactionId : null;
	}

	public function setPaymentTransactionId(?int $id): self
	{
		$this->paymentTransactionId = $id;

		return $this;
	}

	public function getDriverCode(): string
	{
		return $this->driverCode;
	}

	public function getIdempotencyKey(): string
	{
		return $this->idempotencyKey;
	}

	public function getExternalCheckoutId(): ?string
	{
		return $this->externalCheckoutId;
	}

	public function setExternalCheckoutId(?string $id): self
	{
		$this->externalCheckoutId = $id;

		return $this;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = $state;
		if (in_array($state, [self::STATE_SUCCEEDED, self::STATE_FAILED, self::STATE_CANCELLED], true)) {
			$this->completedAt = new \DateTimeImmutable();
		}

		return $this;
	}

	public function getAmountMinor(): int
	{
		return (int) $this->amountMinor;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function getTenderType(): string
	{
		return $this->tenderType;
	}

	public function getCashTenderedMinor(): ?int
	{
		return null !== $this->cashTenderedMinor ? (int) $this->cashTenderedMinor : null;
	}

	public function getCashChangeMinor(): ?int
	{
		return null !== $this->cashChangeMinor ? (int) $this->cashChangeMinor : null;
	}

	public function setCashAmounts(?int $tenderedMinor, ?int $changeMinor): self
	{
		$this->cashTenderedMinor = $tenderedMinor;
		$this->cashChangeMinor = $changeMinor;

		return $this;
	}

	public function getFailureReason(): ?string
	{
		return $this->failureReason;
	}

	public function setFailureReason(?string $reason): self
	{
		$this->failureReason = $reason;

		return $this;
	}

	public function isTerminal(): bool
	{
		return in_array($this->state, [self::STATE_SUCCEEDED, self::STATE_FAILED, self::STATE_CANCELLED], true);
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'posSessionId' => $this->getPosSessionId(),
			'terminalId' => $this->getTerminalId(),
			'orderId' => $this->getOrderId(),
			'paymentTransactionId' => $this->getPaymentTransactionId(),
			'driverCode' => $this->getDriverCode(),
			'externalCheckoutId' => $this->getExternalCheckoutId(),
			'state' => $this->getState(),
			'amountMinor' => $this->getAmountMinor(),
			'currencyCode' => $this->getCurrencyCode(),
			'tenderType' => $this->getTenderType(),
			'cashTenderedMinor' => $this->getCashTenderedMinor(),
			'cashChangeMinor' => $this->getCashChangeMinor(),
			'failureReason' => $this->getFailureReason(),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'completedAt' => $this->completedAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
