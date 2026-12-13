<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Append-only immutable ledger for gift card and store credit balance movements.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_credit_ledger')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_credit_ledger_idempotency', columns: ['site_id', 'idempotency_key'])]
#[ORM\Index(name: 'idx_ecom_credit_ledger_inst', columns: ['site_id', 'instrument_type', 'instrument_id', 'created_at'])]
#[ORM\Index(name: 'idx_ecom_credit_ledger_ref', columns: ['site_id', 'instrument_type', 'reference_type', 'reference_id'])]
class CreditLedgerEntry
{
	public const INSTRUMENT_GIFT_CARD = 'gift_card';
	public const INSTRUMENT_STORE_CREDIT = 'store_credit';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'instrument_type', type: Types::STRING, length: 32)]
	private string $instrumentType;

	#[ORM\Column(name: 'instrument_id', type: Types::BIGINT)]
	private int $instrumentId;

	#[ORM\Column(name: 'delta_minor', type: Types::BIGINT)]
	private int $deltaMinor;

	#[ORM\Column(name: 'balance_after_minor', type: Types::BIGINT)]
	private int $balanceAfterMinor;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode;

	#[ORM\Column(type: Types::STRING, length: 64)]
	private string $reason;

	#[ORM\Column(name: 'reference_type', type: Types::STRING, length: 64, nullable: true)]
	private ?string $referenceType;

	#[ORM\Column(name: 'reference_id', type: Types::BIGINT, nullable: true)]
	private ?int $referenceId;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)]
	private string $idempotencyKey;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		string $instrumentType,
		int $instrumentId,
		int $deltaMinor,
		int $balanceAfterMinor,
		string $currencyCode,
		string $reason,
		string $idempotencyKey,
		?string $referenceType = null,
		?int $referenceId = null,
	) {
		$this->siteId = $siteId;
		$this->instrumentType = $instrumentType;
		$this->instrumentId = $instrumentId;
		$this->deltaMinor = $deltaMinor;
		$this->balanceAfterMinor = $balanceAfterMinor;
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->reason = $reason;
		$this->idempotencyKey = $idempotencyKey;
		$this->referenceType = $referenceType;
		$this->referenceId = $referenceId;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getDeltaMinor(): int
	{
		return $this->deltaMinor;
	}

	public function getBalanceAfterMinor(): int
	{
		return $this->balanceAfterMinor;
	}

	public function getInstrumentId(): int
	{
		return $this->instrumentId;
	}
}
