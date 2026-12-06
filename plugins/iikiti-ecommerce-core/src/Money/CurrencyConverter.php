<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Money;

use iikiti\Extension\EcommerceCore\Repository\ExchangeRateRepository;
use Symfony\Component\Intl\Currencies;

/**
 * Converts Money between currencies using site-scoped exchange rates while respecting
 * source and target ISO-4217 minor-unit scales.
 */
final readonly class CurrencyConverter
{
	public function __construct(
		private ExchangeRateRepository $exchangeRateRepository,
	) {
	}

	public function convert(
		Money $amount,
		string $targetCurrency,
		int $siteId,
		\RoundingMode $mode = \RoundingMode::HalfEven,
	): Money {
		$target = strtoupper(trim($targetCurrency));
		if ($amount->currencyCode === $target) {
			return $amount;
		}
		if (!Currencies::exists($target)) {
			throw new \InvalidArgumentException(sprintf('Unknown target currency "%s".', $targetCurrency));
		}

		$rate = $this->resolveRate($siteId, $amount->currencyCode, $target);

		return $this->convertWithRate($amount, $target, $rate, $mode);
	}

	public function convertWithRate(
		Money $amount,
		string $targetCurrency,
		string $rate,
		\RoundingMode $mode = \RoundingMode::HalfEven,
	): Money {
		$target = strtoupper(trim($targetCurrency));
		if ($amount->currencyCode === $target) {
			return $amount;
		}

		$sourceDigits = $amount->getFractionDigits();
		$targetDigits = Currencies::getFractionDigits($target);
		$shift = $targetDigits - $sourceDigits;

		$scaledRate = self::shiftDecimalString($rate, $shift);
		$scaled = $amount->multiply($scaledRate, $mode);

		return new Money($scaled->amountMinor, $target);
	}

	private static function shiftDecimalString(string $decimal, int $shift): string
	{
		$trimmed = trim($decimal);
		if (1 !== preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $trimmed, $m)) {
			throw new \InvalidArgumentException(sprintf('Invalid exchange rate "%s".', $decimal));
		}

		$sign = $m[1];
		$intPart = $m[2];
		$fracPart = $m[3] ?? '';
		$digits = $intPart.$fracPart;
		$dotPos = strlen($intPart) + $shift;

		if ($dotPos <= 0) {
			return $sign.'0.'.str_repeat('0', -$dotPos).$digits;
		}
		if ($dotPos >= strlen($digits)) {
			return $sign.$digits.str_repeat('0', $dotPos - strlen($digits));
		}

		return $sign.substr($digits, 0, $dotPos).'.'.substr($digits, $dotPos);
	}

	public function resolveRate(int $siteId, string $baseCurrency, string $targetCurrency): string
	{
		$base = strtoupper(trim($baseCurrency));
		$target = strtoupper(trim($targetCurrency));
		if ($base === $target) {
			return '1.00000000';
		}

		$direct = $this->exchangeRateRepository->findRate($siteId, $base, $target);
		if (null !== $direct) {
			return $direct->getRate();
		}

		$inverse = $this->exchangeRateRepository->findRate($siteId, $target, $base);
		if (null !== $inverse && (float) $inverse->getRate() > 0.0) {
			return number_format(1.0 / (float) $inverse->getRate(), 8, '.', '');
		}

		throw new \RuntimeException(sprintf('No exchange rate configured for site %d from %s to %s.', $siteId, $base, $target));
	}
}
