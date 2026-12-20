<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Money;

use Symfony\Component\Intl\Currencies;

/**
 * Immutable monetary value object storing integer minor units and an ISO-4217 currency code.
 *
 * Uses pure PHP 8.5 exact integer-scaled decimal arithmetic with explicit int64 overflow guards
 * (zero float casts in multiply/allocate, no ext-bcmath dependency).
 */
final readonly class Money
{
	public string $currencyCode;

	public function __construct(
		public int $amountMinor,
		string $currencyCode,
	) {
		$normalized = strtoupper(trim($currencyCode));
		if (3 !== strlen($normalized) || !Currencies::exists($normalized)) {
			throw new \InvalidArgumentException(sprintf('Invalid ISO-4217 currency code "%s".', $currencyCode));
		}

		$this->currencyCode = $normalized;
	}

	public static function zero(string $currencyCode): self
	{
		return new self(0, $currencyCode);
	}

	public static function ofMinor(int $amountMinor, string $currencyCode): self
	{
		return new self($amountMinor, $currencyCode);
	}

	public function getFractionDigits(): int
	{
		return Currencies::getFractionDigits($this->currencyCode);
	}

	public static function fractionDigitsFor(string $currencyCode): int
	{
		$normalized = strtoupper(trim($currencyCode));
		if (3 !== strlen($normalized) || !Currencies::exists($normalized)) {
			throw new \InvalidArgumentException(sprintf('Invalid ISO-4217 currency code "%s".', $currencyCode));
		}

		return Currencies::getFractionDigits($normalized);
	}

	/**
	 * Convert a major-unit float (e.g. 12.34 USD or 1000 JPY) returned by an external
	 * carrier/tax API into exact integer minor units for the given ISO-4217 currency.
	 */
	public static function fromMajorFloat(float $major, string $currencyCode): self
	{
		$digits = self::fractionDigitsFor($currencyCode);
		$factor = 10 ** $digits;

		return new self((int) round($major * $factor), $currencyCode);
	}

	public function toMajorFloat(): float
	{
		$digits = $this->getFractionDigits();
		if (0 === $digits) {
			return (float) $this->amountMinor;
		}

		return $this->amountMinor / (10 ** $digits);
	}

	public function add(self $other): self
	{
		$this->assertSameCurrency($other);

		if ($other->amountMinor > 0 && $this->amountMinor > PHP_INT_MAX - $other->amountMinor) {
			throw new MoneyOverflowException('Money addition overflowed int64.');
		}
		if ($other->amountMinor < 0 && $this->amountMinor < PHP_INT_MIN - $other->amountMinor) {
			throw new MoneyOverflowException('Money addition underflowed int64.');
		}

		return new self($this->amountMinor + $other->amountMinor, $this->currencyCode);
	}

	public function subtract(self $other): self
	{
		$this->assertSameCurrency($other);

		if ($other->amountMinor < 0 && $this->amountMinor > PHP_INT_MAX + $other->amountMinor) {
			throw new MoneyOverflowException('Money subtraction overflowed int64.');
		}
		if ($other->amountMinor > 0 && $this->amountMinor < PHP_INT_MIN + $other->amountMinor) {
			throw new MoneyOverflowException('Money subtraction underflowed int64.');
		}

		return new self($this->amountMinor - $other->amountMinor, $this->currencyCode);
	}

	public function negate(): self
	{
		if (PHP_INT_MIN === $this->amountMinor) {
			throw new MoneyOverflowException('Cannot negate PHP_INT_MIN minor units.');
		}

		return new self(-$this->amountMinor, $this->currencyCode);
	}

	/**
	 * Multiply by an exact decimal string factor (e.g. "0.15", "1.015") using exact
	 * integer-scaled decimal arithmetic (no IEEE-754 float casts) and PHP 8.5 RoundingMode.
	 */
	public function multiply(string $factor, \RoundingMode $mode = \RoundingMode::HalfEven): self
	{
		$trimmed = trim($factor);
		if (1 !== preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $trimmed, $m)) {
			throw new \InvalidArgumentException(sprintf('Invalid numeric multiplier "%s".', $factor));
		}

		$factorNeg = '-' === $m[1];
		$intPart = ltrim($m[2], '0');
		$fracPart = rtrim($m[3] ?? '', '0');
		$scale = strlen($fracPart);
		$digits = ltrim($intPart.$fracPart, '0');

		if (0 === $this->amountMinor || '' === $digits) {
			return new self(0, $this->currencyCode);
		}

		$resultNeg = ($this->amountMinor < 0) !== $factorNeg;
		$absAmount = ltrim((string) $this->amountMinor, '-');
		$product = self::multiplyDecimalStrings($absAmount, $digits);

		if (0 === $scale) {
			return new self(self::decimalStringToInt64($product, $resultNeg), $this->currencyCode);
		}

		$len = strlen($product);
		if ($len <= $scale) {
			$quotient = '0';
			$remainder = str_pad($product, $scale, '0', STR_PAD_LEFT);
		} else {
			$quotient = substr($product, 0, $len - $scale);
			$remainder = substr($product, $len - $scale);
		}

		$half = '5'.str_repeat('0', $scale - 1);
		$cmpHalf = strcmp($remainder, $half);
		$hasRemainder = '' !== ltrim($remainder, '0');
		$lastDigit = (int) $quotient[strlen($quotient) - 1];

		$increment = match ($mode) {
			\RoundingMode::HalfEven => $cmpHalf > 0 || (0 === $cmpHalf && 1 === ($lastDigit % 2)),
			\RoundingMode::HalfOdd => $cmpHalf > 0 || (0 === $cmpHalf && 0 === ($lastDigit % 2)),
			\RoundingMode::HalfAwayFromZero => $cmpHalf >= 0,
			\RoundingMode::HalfTowardsZero => $cmpHalf > 0,
			\RoundingMode::TowardsZero => false,
			\RoundingMode::AwayFromZero => $hasRemainder,
			\RoundingMode::PositiveInfinity => !$resultNeg && $hasRemainder,
			\RoundingMode::NegativeInfinity => $resultNeg && $hasRemainder,
		};

		if ($increment) {
			$quotient = self::addOneToDecimalString($quotient);
		}

		return new self(self::decimalStringToInt64($quotient, $resultNeg), $this->currencyCode);
	}

	/**
	 * Allocate this monetary amount across non-negative integer ratios using exact
	 * integer division & largest-remainder method (zero float casts, zero lost minor units).
	 *
	 * @param non-empty-list<int> $ratios
	 *
	 * @return list<self>
	 */
	public function allocate(array $ratios): array
	{
		$totalRatio = 0;
		foreach ($ratios as $ratio) {
			if ($ratio < 0) {
				throw new \InvalidArgumentException('Allocation ratios must be non-negative integers.');
			}
			if ($ratio > PHP_INT_MAX - $totalRatio) {
				throw new MoneyOverflowException('Allocation ratio sum overflowed int64.');
			}
			$totalRatio += $ratio;
		}
		if ($totalRatio <= 0) {
			throw new \InvalidArgumentException('Sum of allocation ratios must be greater than zero.');
		}

		$isNeg = $this->amountMinor < 0;
		$absAmount = ltrim((string) $this->amountMinor, '-');
		$shares = [];
		$remainders = [];
		$allocatedSum = 0;

		foreach ($ratios as $index => $ratio) {
			$prod = self::multiplyDecimalStrings($absAmount, (string) $ratio);
			[$q, $r] = self::divModDecimalString($prod, $totalRatio);
			$base = self::decimalStringToInt64($q, $isNeg);
			$shares[$index] = $base;
			$remainders[$index] = $r;
			$allocatedSum += $base;
		}

		$leftover = $this->amountMinor - $allocatedSum;
		$indices = array_keys($ratios);
		usort($indices, static function (int $a, int $b) use ($remainders): int {
			$cmp = $remainders[$b] <=> $remainders[$a];

			return 0 !== $cmp ? $cmp : ($a <=> $b);
		});

		$step = $leftover >= 0 ? 1 : -1;
		$remainingUnits = abs($leftover);
		for ($i = 0; $i < $remainingUnits; ++$i) {
			$shares[$indices[$i % count($indices)]] += $step;
		}

		$result = [];
		foreach ($shares as $share) {
			$result[] = new self($share, $this->currencyCode);
		}

		return $result;
	}

	public function equals(self $other): bool
	{
		return $this->amountMinor === $other->amountMinor && $this->currencyCode === $other->currencyCode;
	}

	public function compareTo(self $other): int
	{
		$this->assertSameCurrency($other);

		return $this->amountMinor <=> $other->amountMinor;
	}

	public function isZero(): bool
	{
		return 0 === $this->amountMinor;
	}

	public function isNegative(): bool
	{
		return $this->amountMinor < 0;
	}

	public function isPositive(): bool
	{
		return $this->amountMinor > 0;
	}

	public function toMajorDecimalString(): string
	{
		$digits = $this->getFractionDigits();
		if (0 === $digits) {
			return (string) $this->amountMinor;
		}

		$sign = $this->amountMinor < 0 ? '-' : '';
		$abs = ltrim((string) $this->amountMinor, '-');
		$padded = str_pad($abs, $digits + 1, '0', STR_PAD_LEFT);
		$major = substr($padded, 0, -$digits);
		$minor = substr($padded, -$digits);

		return $sign.$major.'.'.$minor;
	}

	public function format(string $locale = 'en_US'): string
	{
		$formatter = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
		$digits = $this->getFractionDigits();
		$divisor = 10 ** $digits;
		$formatted = $formatter->formatCurrency($this->amountMinor / $divisor, $this->currencyCode);

		return '' !== $formatted ? $formatted : $this->currencyCode.' '.$this->toMajorDecimalString();
	}

	private function assertSameCurrency(self $other): void
	{
		if ($this->currencyCode !== $other->currencyCode) {
			throw new \InvalidArgumentException(sprintf('Currency mismatch: cannot combine %s and %s.', $this->currencyCode, $other->currencyCode));
		}
	}

	private static function multiplyDecimalStrings(string $a, string $b): string
	{
		$a = ltrim($a, '0');
		$b = ltrim($b, '0');
		if ('' === $a || '' === $b) {
			return '0';
		}

		$lenA = strlen($a);
		$lenB = strlen($b);
		$acc = array_fill(0, $lenA + $lenB, 0);

		for ($i = $lenA - 1; $i >= 0; --$i) {
			$da = (int) $a[$i];
			for ($j = $lenB - 1; $j >= 0; --$j) {
				$sum = $da * (int) $b[$j] + $acc[$i + $j + 1];
				$acc[$i + $j + 1] = $sum % 10;
				$acc[$i + $j] += intdiv($sum, 10);
			}
		}

		$result = ltrim(implode('', $acc), '0');

		return '' === $result ? '0' : $result;
	}

	private static function addOneToDecimalString(string $digits): string
	{
		$carry = 1;
		$out = $digits;
		for ($i = strlen($out) - 1; $i >= 0 && $carry > 0; --$i) {
			$sum = (int) $out[$i] + $carry;
			$out[$i] = (string) ($sum % 10);
			$carry = intdiv($sum, 10);
		}

		return $carry > 0 ? '1'.$out : $out;
	}

	/**
	 * @return array{0: string, 1: int}
	 */
	private static function divModDecimalString(string $dividend, int $divisor): array
	{
		$quotient = '';
		$rem = 0;
		$len = strlen($dividend);
		for ($i = 0; $i < $len; ++$i) {
			$cur = $rem * 10 + (int) $dividend[$i];
			$q = intdiv($cur, $divisor);
			$rem = $cur % $divisor;
			if ('' !== $quotient || $q > 0) {
				$quotient .= (string) $q;
			}
		}

		return ['' === $quotient ? '0' : $quotient, $rem];
	}

	private static function decimalStringToInt64(string $digits, bool $negative): int
	{
		$normalized = ltrim($digits, '0');
		if ('' === $normalized) {
			return 0;
		}

		$maxStr = (string) PHP_INT_MAX;
		$minAbsStr = ltrim((string) PHP_INT_MIN, '-');
		$limit = $negative ? $minAbsStr : $maxStr;

		if (strlen($normalized) > strlen($limit) || (strlen($normalized) === strlen($limit) && strcmp($normalized, $limit) > 0)) {
			throw new MoneyOverflowException('Money calculation overflowed int64.');
		}

		if ($negative && $normalized === $minAbsStr) {
			return PHP_INT_MIN;
		}

		$val = (int) $normalized;

		return $negative ? -$val : $val;
	}
}
