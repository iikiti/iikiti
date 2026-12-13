<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Service;

/**
 * Pure frequentist statistics engine for A/B experiments:
 * - Pooled two-proportion z-test with two-tailed p-value (Abramowitz & Stegun erfc)
 * - 95% Wilson score confidence intervals
 * - Relative & absolute lift
 * - Minimum sample size guardrail
 * - Sample Ratio Mismatch (SRM) chi-squared goodness-of-fit check (p < 0.001)
 */
final readonly class FrequentistStatisticsCalculator
{
	/**
	 * @param array{exposures: int, conversions: int} $control
	 * @param array{exposures: int, conversions: int} $variant
	 *
	 * @return array{
	 *     controlRate: float,
	 *     variantRate: float,
	 *     absoluteLift: float,
	 *     relativeLift: ?float,
	 *     zScore: ?float,
	 *     pValue: ?float,
	 *     isSignificant: bool,
	 *     meetsMinSample: bool,
	 *     controlCi: array{low: float, high: float},
	 *     variantCi: array{low: float, high: float}
	 * }
	 */
	public function compareVariant(
		array $control,
		array $variant,
		int $minSampleSize = 100,
		int $confidenceLevel = 95,
	): array {
		$n1 = max(0, $control['exposures']);
		$c1 = max(0, min($n1, $control['conversions']));
		$n2 = max(0, $variant['exposures']);
		$c2 = max(0, min($n2, $variant['conversions']));

		$p1 = $n1 > 0 ? $c1 / $n1 : 0.0;
		$p2 = $n2 > 0 ? $c2 / $n2 : 0.0;
		$absLift = $p2 - $p1;
		$relLift = $p1 > 0.0 ? ($p2 - $p1) / $p1 : null;
		$meetsMinSample = $n1 >= $minSampleSize && $n2 >= $minSampleSize;

		$zScore = null;
		$pValue = null;
		$isSignificant = false;
		$alpha = match ($confidenceLevel) {
			90 => 0.10,
			99 => 0.01,
			default => 0.05,
		};

		if ($n1 > 0 && $n2 > 0) {
			$pooled = ($c1 + $c2) / ($n1 + $n2);
			$se = sqrt($pooled * (1.0 - $pooled) * ((1.0 / $n1) + (1.0 / $n2)));
			if ($se > 0.0) {
				$zScore = ($p2 - $p1) / $se;
				$pValue = $this->erfc(abs($zScore) / sqrt(2.0));
				$isSignificant = $meetsMinSample && $pValue < $alpha;
			}
		}

		$ciZ = match ($confidenceLevel) {
			90 => 1.6448536269514722,
			99 => 2.5758293035489004,
			default => 1.959963984540054,
		};

		return [
			'controlRate' => round($p1, 6),
			'variantRate' => round($p2, 6),
			'absoluteLift' => round($absLift, 6),
			'relativeLift' => null !== $relLift ? round($relLift, 6) : null,
			'zScore' => null !== $zScore ? round($zScore, 4) : null,
			'pValue' => null !== $pValue ? round($pValue, 6) : null,
			'isSignificant' => $isSignificant,
			'meetsMinSample' => $meetsMinSample,
			'controlCi' => $this->wilsonInterval($c1, $n1, $ciZ),
			'variantCi' => $this->wilsonInterval($c2, $n2, $ciZ),
		];
	}

	/**
	 * @return array{low: float, high: float}
	 */
	public function wilsonInterval(int $successes, int $trials, float $z = 1.959963984540054): array
	{
		if ($trials <= 0) {
			return ['low' => 0.0, 'high' => 0.0];
		}

		$p = $successes / $trials;
		$z2 = $z * $z;
		$denom = 1.0 + ($z2 / $trials);
		$center = ($p + ($z2 / (2.0 * $trials))) / $denom;
		$margin = ($z * sqrt(($p * (1.0 - $p) + ($z2 / (4.0 * $trials))) / $trials)) / $denom;

		return [
			'low' => round(max(0.0, $center - $margin), 6),
			'high' => round(min(1.0, $center + $margin), 6),
		];
	}

	/**
	 * Sample Ratio Mismatch (SRM) chi-squared check across variants.
	 * Flags mismatch when chi-squared exceeds the critical value for p < 0.001.
	 *
	 * @param list<array{exposures: int, weightBps: int}> $variants
	 *
	 * @return array{detected: bool, chiSquared: float, totalExposures: int}
	 */
	public function checkSampleRatioMismatch(array $variants): array
	{
		$totalExposures = 0;
		$totalWeight = 0;
		$activeCount = 0;
		foreach ($variants as $v) {
			$w = max(0, $v['weightBps']);
			if ($w <= 0) {
				continue;
			}
			++$activeCount;
			$totalExposures += max(0, $v['exposures']);
			$totalWeight += $w;
		}

		$df = $activeCount - 1;
		if ($df < 1 || $totalExposures < 50 || $totalWeight <= 0) {
			return ['detected' => false, 'chiSquared' => 0.0, 'totalExposures' => $totalExposures];
		}

		$chi2 = 0.0;
		foreach ($variants as $v) {
			$expected = $totalExposures * (max(0, $v['weightBps']) / $totalWeight);
			if ($expected <= 0.0) {
				continue;
			}
			$diff = max(0, $v['exposures']) - $expected;
			$chi2 += ($diff * $diff) / $expected;
		}

		// Critical chi-squared values at p = 0.001 for df 1..5 (fallback approximation for df > 5).
		$critical = match ($df) {
			1 => 10.828,
			2 => 13.816,
			3 => 16.266,
			4 => 18.467,
			5 => 20.515,
			default => $df + 3.0902 * sqrt(2.0 * $df) + 3.0,
		};

		return [
			'detected' => $chi2 > $critical,
			'chiSquared' => round($chi2, 4),
			'totalExposures' => $totalExposures,
		];
	}

	/**
	 * Abramowitz & Stegun 7.1.26 complementary error function approximation (max error 1.5e-7).
	 */
	private function erfc(float $x): float
	{
		$z = abs($x);
		$t = 1.0 / (1.0 + 0.3275911 * $z);
		$poly = $t * (0.254829592 + $t * (-0.284496736 + $t * (1.421413741 + $t * (-1.453152027 + $t * 1.061405429))));
		$res = $poly * exp(-$z * $z);

		return $x >= 0.0 ? $res : 2.0 - $res;
	}
}
