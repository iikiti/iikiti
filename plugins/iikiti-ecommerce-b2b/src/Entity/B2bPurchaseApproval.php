<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_approval_requests')]
#[ORM\Index(name: 'idx_ecom_b2b_approval_company_state', columns: ['site_id', 'company_id', 'state', 'created_at'])]
class B2bPurchaseApproval
{
	public const string STATE_PENDING = 'pending';
	public const string STATE_APPROVED = 'approved';
	public const string STATE_REJECTED = 'rejected';
	public const string STATE_CANCELLED = 'cancelled';
	public const string STATE_CONVERTED = 'converted';
	public const string STATE_EXPIRED = 'expired';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'company_id', type: Types::BIGINT)]
	private int $companyId;

	#[ORM\Column(name: 'requested_by_user_id', type: Types::BIGINT)]
	private int $requestedByUserId;

	#[ORM\Column(name: 'cart_id', type: Types::BIGINT, nullable: true)]
	private ?int $cartId = null;

	#[ORM\Column(name: 'po_number', type: Types::STRING, length: 100, nullable: true)]
	private ?string $poNumber = null;

	#[ORM\Column(name: 'payment_method_code', type: Types::STRING, length: 32)]
	private string $paymentMethodCode = 'net_terms';

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'cart_snapshot_json', type: Types::JSON)]
	private array $cartSnapshotJson;

	#[ORM\Column(name: 'estimated_total_minor', type: Types::BIGINT)]
	private int $estimatedTotalMinor;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'state', type: Types::STRING, length: 24)]
	private string $state = self::STATE_PENDING;

	#[ORM\Column(name: 'decided_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $decidedByUserId = null;

	#[ORM\Column(name: 'decided_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $decidedAt = null;

	#[ORM\Column(name: 'decision_note', type: Types::TEXT, nullable: true)]
	private ?string $decisionNote = null;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT, nullable: true)]
	private ?int $orderId = null;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param array<string, mixed> $cartSnapshotJson
	 */
	public function __construct(
		int $siteId,
		int $companyId,
		int $requestedByUserId,
		?int $cartId,
		?string $poNumber,
		string $paymentMethodCode,
		array $cartSnapshotJson,
		int $estimatedTotalMinor,
		string $currencyCode,
		\DateTimeImmutable $expiresAt,
	) {
		$this->siteId = $siteId;
		$this->companyId = $companyId;
		$this->requestedByUserId = $requestedByUserId;
		$this->cartId = $cartId;
		$this->poNumber = null !== $poNumber && '' !== trim($poNumber) ? substr(trim($poNumber), 0, 100) : null;
		$this->paymentMethodCode = substr(trim($paymentMethodCode), 0, 32);
		$this->cartSnapshotJson = $cartSnapshotJson;
		$this->estimatedTotalMinor = max(0, $estimatedTotalMinor);
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->expiresAt = $expiresAt;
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

	public function getCompanyId(): int
	{
		return $this->companyId;
	}

	public function getRequestedByUserId(): int
	{
		return $this->requestedByUserId;
	}

	public function getCartId(): ?int
	{
		return $this->cartId;
	}

	public function getPoNumber(): ?string
	{
		return $this->poNumber;
	}

	public function getPaymentMethodCode(): string
	{
		return $this->paymentMethodCode;
	}

	/** @return array<string, mixed> */
	public function getCartSnapshotJson(): array
	{
		return $this->cartSnapshotJson;
	}

	public function getEstimatedTotalMinor(): int
	{
		return $this->estimatedTotalMinor;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = $state;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getDecidedByUserId(): ?int
	{
		return $this->decidedByUserId;
	}

	public function getDecidedAt(): ?\DateTimeImmutable
	{
		return $this->decidedAt;
	}

	public function getDecisionNote(): ?string
	{
		return $this->decisionNote;
	}

	public function recordDecision(int $userId, ?string $note): self
	{
		$this->decidedByUserId = $userId;
		$this->decidedAt = new \DateTimeImmutable();
		$this->decisionNote = null !== $note && '' !== trim($note) ? trim($note) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getOrderId(): ?int
	{
		return $this->orderId;
	}

	public function setOrderId(?int $orderId): self
	{
		$this->orderId = $orderId;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function isExpiredAt(\DateTimeImmutable $now): bool
	{
		return $this->expiresAt <= $now;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'companyId' => $this->companyId,
			'requestedByUserId' => $this->requestedByUserId,
			'cartId' => $this->cartId,
			'poNumber' => $this->poNumber,
			'paymentMethodCode' => $this->paymentMethodCode,
			'estimatedTotalMinor' => $this->estimatedTotalMinor,
			'currencyCode' => $this->currencyCode,
			'state' => $this->state,
			'decidedByUserId' => $this->decidedByUserId,
			'decidedAt' => $this->decidedAt?->format(\DateTimeInterface::ATOM),
			'decisionNote' => $this->decisionNote,
			'orderId' => $this->orderId,
			'expiresAt' => $this->expiresAt->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
