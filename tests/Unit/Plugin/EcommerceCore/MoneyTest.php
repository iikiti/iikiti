<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\EcommerceCore;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Money\MoneyOverflowException;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
	public function testBasicArithmeticAndFormatting(): void
	{
		$a = Money::ofMinor(1999, 'usd');
		$b = Money::ofMinor(501, 'USD');

		self::assertSame('USD', $a->currencyCode);
		self::assertSame(2, $a->getFractionDigits());
		self::assertSame('19.99', $a->toMajorDecimalString());
		self::assertSame(2500, $a->add($b)->amountMinor);
		self::assertSame(1498, $a->subtract($b)->amountMinor);
		self::assertTrue($a->isPositive());
		self::assertTrue(Money::zero('USD')->isZero());
	}

	public function testZeroAndThreeDecimalCurrencies(): void
	{
		$jpy = Money::ofMinor(1500, 'JPY');
		self::assertSame(0, $jpy->getFractionDigits());
		self::assertSame('1500', $jpy->toMajorDecimalString());

		$kwd = Money::ofMinor(1250, 'KWD');
		self::assertSame(3, $kwd->getFractionDigits());
		self::assertSame('1.250', $kwd->toMajorDecimalString());
	}

	public function testAllocatePreservesExactSum(): void
	{
		$total = Money::ofMinor(100, 'USD');
		$parts = $total->allocate([1, 1, 1]);

		self::assertCount(3, $parts);
		self::assertSame(34, $parts[0]->amountMinor);
		self::assertSame(33, $parts[1]->amountMinor);
		self::assertSame(33, $parts[2]->amountMinor);
		self::assertSame(100, $parts[0]->amountMinor + $parts[1]->amountMinor + $parts[2]->amountMinor);
	}

	public function testMultiplyUsesBankersRoundingByDefault(): void
	{
		$m = Money::ofMinor(105, 'USD');
		// 105 * 0.1 = 10.5 -> HalfEven rounds to 10
		self::assertSame(10, $m->multiply('0.1')->amountMinor);
		// HalfAwayFromZero rounds to 11
		self::assertSame(11, $m->multiply('0.1', \RoundingMode::HalfAwayFromZero)->amountMinor);
		// Exact decimal midpoint: 100 * 1.015 = 101.5 -> HalfEven rounds to 102 (float would fail at 101.49999999999999)
		self::assertSame(102, Money::ofMinor(100, 'USD')->multiply('1.015')->amountMinor);
		// PHP_INT_MIN decimal formatting must not emit scientific notation
		self::assertStringStartsWith('-', Money::ofMinor(PHP_INT_MIN, 'USD')->toMajorDecimalString());
		self::assertStringNotContainsString('E', Money::ofMinor(PHP_INT_MIN, 'USD')->toMajorDecimalString());
	}

	public function testOverflowThrowsMoneyOverflowException(): void
	{
		$max = Money::ofMinor(PHP_INT_MAX, 'USD');
		$this->expectException(MoneyOverflowException::class);
		$max->add(Money::ofMinor(1, 'USD'));
	}

	public function testCurrencyMismatchThrows(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		Money::ofMinor(100, 'USD')->add(Money::ofMinor(100, 'EUR'));
	}
}
