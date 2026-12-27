<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Service;

use iikiti\Extension\EcommerceCore\Money\CurrencyConverter;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use Symfony\Component\Intl\Currencies;

/**
 * Pure integer arithmetic for loyalty earn/redemption conversions with multi-currency
 * support and zero-decimal currency safety (e.g., JPY).
 */
final readonly class LoyaltyConversionService
{
	public function __construct(
		private CurrencyConverter $currencyConverter,
	) {
	}

	/**
	 * Computes points earned for an eligible spend amount (in any supported currency),
	 * converted into the program's base currency, and scaled by the tier multiplier in bps.
	 */
	public function calculateEarnPoints(
		LoyaltyProgram $program,
		Money $eligibleSpend,
		int $earnMultiplierBps = 10000,
	): int {
		if ($eligibleSpend->amountMinor <= 0 || $program->getEarnPointsPerUnit() <= 0) {
			return 0;
		}

		$baseMoney = $this->toBaseCurrency($program, $eligibleSpend);
		$basePoints = self::computeBaseEarnPoints(
			$baseMoney->amountMinor,
			$baseMoney->getFractionDigits(),
			$program->getEarnPointsPerUnit(),
		);

		return self::applyMultiplierBps($basePoints, $earnMultiplierBps);
	}

	/**
	 * Pure integer earn math: floor(amountMinor * earnPointsPerUnit / 10^fractionDigits).
	 */
	public static function computeBaseEarnPoints(int $amountMinor, int $fractionDigits, int $earnPointsPerUnit): int
	{
		if ($amountMinor <= 0 || $earnPointsPerUnit <= 0) {
			return 0;
		}

		$divisor = self::pow10($fractionDigits);

		return intdiv(self::safeMul($amountMinor, $earnPointsPerUnit), $divisor);
	}

	public static function applyMultiplierBps(int $basePoints, int $multiplierBps): int
	{
		if ($basePoints <= 0 || $multiplierBps <= 0) {
			return 0;
		}

		return intdiv(self::safeMul($basePoints, $multiplierBps), 10000);
	}

	/**
	 * Converts a positive point count into its monetary equivalent in the target currency.
	 */
	public function pointsToMoney(LoyaltyProgram $program, int $points, string $targetCurrency): Money
	{
		$target = strtoupper(trim($targetCurrency));
		if ($points <= 0) {
			return Money::zero($target);
		}

		$baseCurrency = $program->getBaseCurrencyCode();
		$baseDigits = Currencies::getFractionDigits($baseCurrency);
		$baseMinor = self::computeRedeemBaseMinor($points, $baseDigits, $program->getRedeemPointsPerUnit());
		$baseMoney = Money::ofMinor($baseMinor, $baseCurrency);

		return $this->currencyConverter->convert($baseMoney, $target, $program->getSiteId(), \RoundingMode::HalfEven);
	}

	/**
	 * Converts a desired monetary discount (in checkout currency) into whole points required
	 * (rounded up so the customer never under-pays points for a discount).
	 */
	public function moneyToPoints(LoyaltyProgram $program, Money $amount): int
	{
		if ($amount->amountMinor <= 0) {
			return 0;
		}

		$baseMoney = $this->toBaseCurrency($program, $amount);
		$divisor = self::pow10($baseMoney->getFractionDigits());
		$numerator = self::safeMul($baseMoney->amountMinor, $program->getRedeemPointsPerUnit());

		return intdiv($numerator + $divisor - 1, $divisor);
	}

	public static function computeRedeemBaseMinor(int $points, int $fractionDigits, int $redeemPointsPerUnit): int
	{
		if ($points <= 0 || $redeemPointsPerUnit <= 0) {
			return 0;
		}

		$factor = self::pow10($fractionDigits);

		return intdiv(self::safeMul($points, $factor), $redeemPointsPerUnit);
	}

	/**
	 * Computes the maximum monetary discount allowed for an order under max_redeem_percent.
	 */
	public static function computeMaxRedeemableMinor(int $remainingDueMinor, int $maxRedeemPercent): int
	{
		if ($remainingDueMinor <= 0 || $maxRedeemPercent <= 0) {
			return 0;
		}
		$clamped = min(100, $maxRedeemPercent);

		return intdiv(self::safeMul($remainingDueMinor, $clamped), 100);
	}

	public function toBaseCurrency(LoyaltyProgram $program, Money $amount): Money
	{
		$baseCurrency = $program->getBaseCurrencyCode();
		if ($amount->currencyCode === $baseCurrency) {
			return $amount;
		}

		return $this->currencyConverter->convert($amount, $baseCurrency, $program->getSiteId());
	}

	public static function safeMul(int $a, int $b): int
	{
		if (0 === $a || 0 === $b) {
			return 0;
		}
		if ($a > 0 && $b > 0 && $a > intdiv(\PHP_INT_MAX, $b)) {
			throw new \InvalidArgumentException('Loyalty conversion integer overflow.');
		}

		return $a * $b;
	}

	private static function pow10(int $exponent): int
	{
		return match ($exponent) {
			0 => 1,
			1 => 10,
			2 => 100,
			3 => 1000,
			4 => 10000,
			default => 10 ** max(0, $exponent),
		};
	}
}
