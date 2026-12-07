<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Contract\TaxCalculatorInterface;
use iikiti\Extension\EcommerceCore\Contract\TaxRateRecord;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceTax\Entity\TaxExemption;
use iikiti\Extension\EcommerceTax\Entity\TaxJurisdictionRate;

/**
 * National + Regional + Local/Postal layered tax calculator with additive & compound stacking
 * and exact integer rate_ppm math (zero float casts).
 */
final class LayeredJurisdictionTaxCalculator implements TaxCalculatorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ?ProfilerTimer $profilerTimer = null,
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 100;
	}

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null} $destination
	 */
	#[\Override]
	public function supports(int $siteId, array $destination): bool
	{
		return '' !== trim($destination['country']);
	}

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null} $destination
	 *
	 * @return array{totalTax: Money, lines: list<array{label: string, rate: string, amount: Money}>}
	 */
	#[\Override]
	public function calculate(PriceableCartInterface $cart, array $destination, bool $taxInclusive): array
	{
		if (null !== $this->profilerTimer) {
			return $this->profilerTimer->measure(
				'iikiti.ecommerce.tax.calculate',
				fn (): array => $this->doCalculate($cart, $destination, $taxInclusive),
				'ecommerce',
			);
		}

		return $this->doCalculate($cart, $destination, $taxInclusive);
	}

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null} $destination
	 *
	 * @return array{totalTax: Money, lines: list<array{label: string, rate: string, amount: Money}>}
	 */
	private function doCalculate(PriceableCartInterface $cart, array $destination, bool $taxInclusive): array
	{
		$currency = $cart->getCurrencyCode();
		$siteId = $cart->getSiteId();
		$country = strtoupper(trim($destination['country']));
		$region = isset($destination['state']) && '' !== trim($destination['state']) ? strtoupper(trim($destination['state'])) : null;
		$postal = isset($destination['postalCode']) && '' !== trim($destination['postalCode']) ?
			strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $destination['postalCode'])) :
			null;

		$now = new \DateTimeImmutable();

		/** @var list<TaxJurisdictionRate> $candidates */
		$candidates = $this->entityManager->getRepository(TaxJurisdictionRate::class)->findBy([
			'siteId' => $siteId,
			'countryCode' => $country,
		]);

		$matched = $this->resolveLayeredRates($candidates, $region, $postal, 'standard', $now);
		$subtotal = $cart->getSubtotal();

		return $this->computeFromRates($subtotal, $matched, $taxInclusive);
	}

	/**
	 * Pure calculation helper (also directly unit-testable).
	 *
	 * @param list<TaxJurisdictionRate> $rates
	 *
	 * @return array{totalTax: Money, lines: list<array{label: string, rate: string, amount: Money}>}
	 */
	public function computeFromRates(Money $subtotal, array $rates, bool $taxInclusive): array
	{
		$currency = $subtotal->currencyCode;
		if ([] === $rates || $subtotal->amountMinor <= 0) {
			return ['totalTax' => Money::zero($currency), 'lines' => []];
		}

		usort(
			$rates,
			static function (TaxJurisdictionRate $a, TaxJurisdictionRate $b): int {
				$cmp = $a->isCompound() <=> $b->isCompound();

				return 0 !== $cmp ? $cmp : ($a->getPriority() <=> $b->getPriority());
			},
		);

		$totalTax = Money::zero($currency);
		$lines = [];
		$runningBase = $subtotal;

		if ($taxInclusive) {
			// Compute effective combined multiplier in parts-per-million accounting for compound stacking.
			// Additive rates sum on base (1_000_000); compound rates multiply (1 + rate_ppm / 1_000_000).
			$scale = 1_000_000;
			$additivePpm = 0;
			$effectiveScale = $scale;
			foreach ($rates as $rate) {
				$ppm = $rate->getRatePpm();
				if ($ppm <= 0) {
					continue;
				}
				if (!$rate->isCompound()) {
					$additivePpm += $ppm;
					$effectiveScale = $scale + $additivePpm;
				} else {
					$effectiveScale = intdiv($effectiveScale * ($scale + $ppm) + intdiv($scale, 2), $scale);
				}
			}
			if ($effectiveScale <= $scale) {
				return ['totalTax' => Money::zero($currency), 'lines' => []];
			}
			$grossMinor = $subtotal->amountMinor;
			$netMinor = intdiv($grossMinor * $scale + intdiv($effectiveScale, 2), $effectiveScale);
			$runningBase = Money::ofMinor($netMinor, $currency);
		}

		foreach ($rates as $rate) {
			$ppm = $rate->getRatePpm();
			if ($ppm <= 0) {
				continue;
			}
			$base = $rate->isCompound() ? $runningBase->add($totalTax) : $runningBase;
			$factor = sprintf('0.%06d', $ppm);
			$taxAmount = $base->multiply($factor);
			$totalTax = $totalTax->add($taxAmount);
			$lines[] = [
				'label' => $rate->getLabel(),
				'rate' => sprintf('%.4f%%', $ppm / 10000),
				'amount' => $taxAmount,
			];
		}

		return ['totalTax' => $totalTax, 'lines' => $lines];
	}

	/**
	 * @param list<TaxJurisdictionRate> $candidates
	 *
	 * @return list<TaxJurisdictionRate>
	 */
	public function resolveLayeredRates(
		array $candidates,
		?string $region,
		?string $postal,
		string $taxClassCode,
		\DateTimeImmutable $now,
	): array {
		$national = [];
		$regional = [];
		$bestLocal = null;
		$bestLocalPrefixLen = -1;

		foreach ($candidates as $rate) {
			if ($rate->getTaxClassCode() !== $taxClassCode || !$rate->isEffectiveAt($now)) {
				continue;
			}

			$level = $rate->getLevel();
			if (TaxRateRecord::LEVEL_NATIONAL === $level) {
				$national[] = $rate;
			} elseif (TaxRateRecord::LEVEL_REGIONAL === $level && null !== $region && $rate->getRegionCode() === $region) {
				$regional[] = $rate;
			} elseif (TaxRateRecord::LEVEL_LOCAL === $level && null !== $postal) {
				if (null !== $rate->getRegionCode() && $rate->getRegionCode() !== $region) {
					continue;
				}
				$prefix = $rate->getPostalPrefix();
				if (null !== $prefix && '' !== $prefix && str_starts_with($postal, $prefix) && strlen($prefix) > $bestLocalPrefixLen) {
					$bestLocal = $rate;
					$bestLocalPrefixLen = strlen($prefix);
				}
			}
		}

		$result = array_merge($national, $regional);
		if (null !== $bestLocal) {
			$result[] = $bestLocal;
		}

		return $result;
	}

	/**
	 * Checks whether a customer or any of their site-scoped user groups has a verified,
	 * non-expired tax exemption for the given destination.
	 *
	 * @param list<int> $userGroupIds
	 */
	public function isExempt(
		int $siteId,
		?int $userId,
		array $userGroupIds,
		string $country,
		?string $region = null,
		?\DateTimeImmutable $now = null,
	): bool {
		if (null === $userId && [] === $userGroupIds) {
			return false;
		}
		$now ??= new \DateTimeImmutable();
		$normCountry = strtoupper(trim($country));
		$normRegion = null !== $region && '' !== trim($region) ? strtoupper(trim($region)) : null;

		/** @var list<TaxExemption> $exemptions */
		$exemptions = $this->entityManager->getRepository(TaxExemption::class)->findBy(['siteId' => $siteId]);
		foreach ($exemptions as $exemption) {
			if (!$exemption->isValidAt($now)) {
				continue;
			}
			$matchesIdentity = (null !== $userId && $exemption->getUserId() === $userId) ||
				(null !== $exemption->getUserGroupId() && in_array($exemption->getUserGroupId(), $userGroupIds, true));
			if (!$matchesIdentity) {
				continue;
			}
			if (null !== $exemption->getCountryCode() && $exemption->getCountryCode() !== $normCountry) {
				continue;
			}
			if (null !== $exemption->getRegionCode() && $exemption->getRegionCode() !== $normRegion) {
				continue;
			}

			return true;
		}

		return false;
	}
}
