<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_loyalty_ledger')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_loyalty_ledger_idempotency', columns: ['site_id', 'idempotency_key'])]
#[ORM\Index(name: 'idx_ecom_loyalty_ledger_acc', columns: ['site_id', 'account_id', 'created_at'])]
#[ORM\Index(name: 'idx_ecom_loyalty_ledger_ref', columns: ['site_id', 'reference_type', 'reference_id'])]
class LoyaltyLedgerEntry
{
	public const string REASON_ORDER_EARN = 'order_earn';
	public const string REASON_ORDER_REDEEM = 'order_redeem';
	public const string REASON_ORDER_REDEEM_REFUND = 'order_redeem_refund';
	public const string REASON_ORDER_EARN_CLAWBACK = 'order_earn_clawback';
	public const string REASON_MILESTONE_SIGNUP = 'milestone_signup';
	public const string REASON_MILESTONE_FIRST_ORDER = 'milestone_first_order';
	public const string REASON_VERIFIED_REVIEW = 'verified_review';
	public const string REASON_BIRTHDAY_BONUS = 'birthday_bonus';
	public const string REASON_POINTS_EXPIRED = 'points_expired';
	public const string REASON_ADMIN_ADJUSTMENT = 'admin_adjustment';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'account_id', type: Types::BIGINT)]
	private int $accountId;

	#[ORM\Column(name: 'delta_points', type: Types::BIGINT)]
	private int $deltaPoints;

	#[ORM\Column(name: 'balance_after_points', type: Types::BIGINT)]
	private int $balanceAfterPoints;

	#[ORM\Column(name: 'remaining_points', type: Types::BIGINT)]
	private int $remainingPoints = 0;

	#[ORM\Column(name: 'qualifying_points', type: Types::BIGINT)]
	private int $qualifyingPoints = 0;

	#[ORM\Column(name: 'qualifying_spend_minor', type: Types::BIGINT)]
	private int $qualifyingSpendMinor = 0;

	#[ORM\Column(type: Types::STRING, length: 48)]
	private string $reason;

	#[ORM\Column(name: 'reference_type', type: Types::STRING, length: 48, nullable: true)]
	private ?string $referenceType;

	#[ORM\Column(name: 'reference_id', type: Types::BIGINT, nullable: true)]
	private ?int $referenceId;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'expiry_warned_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiryWarnedAt = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'metadata_json', type: Types::JSON, nullable: true)]
	private ?array $metadataJson;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)]
	private string $idempotencyKey;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/**
	 * @param array<string, mixed>|null $metadataJson
	 */
	public function __construct(
		int $siteId,
		int $accountId,
		int $deltaPoints,
		int $balanceAfterPoints,
		int $remainingPoints,
		string $reason,
		string $idempotencyKey,
		int $qualifyingPoints = 0,
		int $qualifyingSpendMinor = 0,
		?string $referenceType = null,
		?int $referenceId = null,
		?\DateTimeImmutable $expiresAt = null,
		?array $metadataJson = null,
		?\DateTimeImmutable $createdAt = null,
	) {
		$this->siteId = $siteId;
		$this->accountId = $accountId;
		$this->deltaPoints = $deltaPoints;
		$this->balanceAfterPoints = $balanceAfterPoints;
		$this->remainingPoints = max(0, $remainingPoints);
		$this->qualifyingPoints = $qualifyingPoints;
		$this->qualifyingSpendMinor = $qualifyingSpendMinor;
		$this->reason = $reason;
		$this->idempotencyKey = $idempotencyKey;
		$this->referenceType = $referenceType;
		$this->referenceId = $referenceId;
		$this->expiresAt = $expiresAt;
		$this->metadataJson = $metadataJson;
		$this->createdAt = $createdAt ?? new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getAccountId(): int
	{
		return $this->accountId;
	}

	public function getDeltaPoints(): int
	{
		return $this->deltaPoints;
	}

	public function getBalanceAfterPoints(): int
	{
		return $this->balanceAfterPoints;
	}

	public function getRemainingPoints(): int
	{
		return $this->remainingPoints;
	}

	public function consumeRemaining(int $points): void
	{
		$this->remainingPoints = max(0, $this->remainingPoints - max(0, $points));
	}

	public function getQualifyingPoints(): int
	{
		return $this->qualifyingPoints;
	}

	public function getQualifyingSpendMinor(): int
	{
		return $this->qualifyingSpendMinor;
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	public function getReferenceType(): ?string
	{
		return $this->referenceType;
	}

	public function getReferenceId(): ?int
	{
		return $this->referenceId;
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function getExpiryWarnedAt(): ?\DateTimeImmutable
	{
		return $this->expiryWarnedAt;
	}

	public function markExpiryWarned(\DateTimeImmutable $warnedAt): void
	{
		$this->expiryWarnedAt = $warnedAt;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getMetadata(): ?array
	{
		return $this->metadataJson;
	}

	public function getIdempotencyKey(): string
	{
		return $this->idempotencyKey;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'deltaPoints' => $this->deltaPoints,
			'balanceAfterPoints' => $this->balanceAfterPoints,
			'remainingPoints' => $this->remainingPoints,
			'qualifyingPoints' => $this->qualifyingPoints,
			'qualifyingSpendMinor' => $this->qualifyingSpendMinor,
			'reason' => $this->reason,
			'referenceType' => $this->referenceType,
			'referenceId' => $this->referenceId,
			'expiresAt' => $this->expiresAt?->format(\DateTimeInterface::ATOM),
			'metadata' => $this->metadataJson,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
