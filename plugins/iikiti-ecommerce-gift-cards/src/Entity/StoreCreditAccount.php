<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_store_credit_accounts')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_sc_site_user_curr', columns: ['site_id', 'user_id', 'currency_code'])]
class StoreCreditAccount
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode;

	#[ORM\Column(name: 'balance_minor', type: Types::BIGINT)]
	private int $balanceMinor = 0;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, int $userId, string $currencyCode)
	{
		$this->siteId = $siteId;
		$this->userId = $userId;
		$this->currencyCode = strtoupper(trim($currencyCode));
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

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function getBalanceMinor(): int
	{
		return $this->balanceMinor;
	}

	public function credit(int $amountMinor): void
	{
		if ($amountMinor <= 0) {
			throw new \InvalidArgumentException('Credit amount must be positive.');
		}
		$this->balanceMinor += $amountMinor;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function debit(int $amountMinor): void
	{
		if ($amountMinor <= 0 || $amountMinor > $this->balanceMinor) {
			throw new \DomainException('Insufficient store credit balance.');
		}
		$this->balanceMinor -= $amountMinor;
		$this->updatedAt = new \DateTimeImmutable();
	}
}
