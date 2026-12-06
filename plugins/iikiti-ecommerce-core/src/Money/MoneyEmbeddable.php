<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Money;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
final class MoneyEmbeddable
{
	#[ORM\Column(name: 'amount_minor', type: Types::BIGINT)]
	private int $amountMinor = 0;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	public function __construct(int $amountMinor = 0, string $currencyCode = 'USD')
	{
		$money = new Money($amountMinor, $currencyCode);
		$this->amountMinor = $money->amountMinor;
		$this->currencyCode = $money->currencyCode;
	}

	public static function fromMoney(Money $money): self
	{
		return new self($money->amountMinor, $money->currencyCode);
	}

	public function toMoney(): Money
	{
		return new Money($this->amountMinor, $this->currencyCode);
	}

	public function getAmountMinor(): int
	{
		return $this->amountMinor;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}
}
