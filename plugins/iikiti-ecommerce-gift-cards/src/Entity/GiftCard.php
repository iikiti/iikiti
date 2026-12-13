<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_gift_cards')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_gc_site_hash', columns: ['site_id', 'code_hash'])]
class GiftCard
{
	public const STATUS_ACTIVE = 'active';
	public const STATUS_DEPLETED = 'depleted';
	public const STATUS_DISABLED = 'disabled';
	public const STATUS_EXPIRED = 'expired';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'code_hash', type: Types::STRING, length: 64)]
	private string $codeHash;

	#[ORM\Column(name: 'code_last4', type: Types::STRING, length: 4)]
	private string $codeLast4;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode;

	#[ORM\Column(name: 'initial_amount_minor', type: Types::BIGINT)]
	private int $initialAmountMinor;

	#[ORM\Column(name: 'balance_minor', type: Types::BIGINT)]
	private int $balanceMinor;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'recipient_email', type: Types::STRING, length: 191, nullable: true)]
	private ?string $recipientEmail = null;

	#[ORM\Column(name: 'issued_order_id', type: Types::BIGINT, nullable: true)]
	private ?int $issuedOrderId = null;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $codeHash,
		string $codeLast4,
		string $currencyCode,
		int $initialAmountMinor,
		?string $recipientEmail = null,
		?\DateTimeImmutable $expiresAt = null,
		?int $issuedOrderId = null,
	) {
		if ($initialAmountMinor <= 0) {
			throw new \InvalidArgumentException('Gift card initial amount must be positive.');
		}
		$this->siteId = $siteId;
		$this->codeHash = $codeHash;
		$this->codeLast4 = strtoupper(substr($codeLast4, -4));
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->initialAmountMinor = $initialAmountMinor;
		$this->balanceMinor = $initialAmountMinor;
		$this->recipientEmail = null !== $recipientEmail && '' !== trim($recipientEmail) ? strtolower(trim($recipientEmail)) : null;
		$this->expiresAt = $expiresAt;
		$this->issuedOrderId = $issuedOrderId;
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

	public function getCodeLast4(): string
	{
		return $this->codeLast4;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function getInitialAmountMinor(): int
	{
		return $this->initialAmountMinor;
	}

	public function getBalanceMinor(): int
	{
		return $this->balanceMinor;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getRecipientEmail(): ?string
	{
		return $this->recipientEmail;
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function isRedeemable(?\DateTimeImmutable $now = null): bool
	{
		if (self::STATUS_ACTIVE !== $this->status || $this->balanceMinor <= 0) {
			return false;
		}
		$now ??= new \DateTimeImmutable();

		return null === $this->expiresAt || $this->expiresAt > $now;
	}

	public function debit(int $amountMinor): void
	{
		if ($amountMinor <= 0 || $amountMinor > $this->balanceMinor) {
			throw new \DomainException('Insufficient gift card balance.');
		}
		$this->balanceMinor -= $amountMinor;
		if (0 === $this->balanceMinor) {
			$this->status = self::STATUS_DEPLETED;
		}
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function credit(int $amountMinor): void
	{
		if ($amountMinor <= 0) {
			throw new \InvalidArgumentException('Credit amount must be positive.');
		}
		$this->balanceMinor += $amountMinor;
		if (self::STATUS_DEPLETED === $this->status) {
			$this->status = self::STATUS_ACTIVE;
		}
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function disable(): void
	{
		$this->status = self::STATUS_DISABLED;
		$this->updatedAt = new \DateTimeImmutable();
	}
}
