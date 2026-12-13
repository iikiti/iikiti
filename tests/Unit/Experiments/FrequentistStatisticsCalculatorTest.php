<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Experiments;

use iikiti\Extension\Experiments\Service\FrequentistStatisticsCalculator;
use PHPUnit\Framework\TestCase;

final class FrequentistStatisticsCalculatorTest extends TestCase
{
	public function testDetectsStatisticallySignificantLiftAndGuardrails(): void
	{
		$calc = new FrequentistStatisticsCalculator();

		$sig = $calc->compareVariant(
			['exposures' => 1000, 'conversions' => 100],
			['exposures' => 1000, 'conversions' => 150],
			minSampleSize: 100,
			confidenceLevel: 95,
		);
		self::assertTrue($sig['meetsMinSample']);
		self::assertTrue($sig['isSignificant']);
		self::assertGreaterThan(0.49, $sig['relativeLift']);
		self::assertLessThan(0.01, $sig['pValue']);

		$underSampled = $calc->compareVariant(
			['exposures' => 20, 'conversions' => 2],
			['exposures' => 20, 'conversions' => 10],
			minSampleSize: 100,
		);
		self::assertFalse($underSampled['meetsMinSample']);
		self::assertFalse($underSampled['isSignificant']);
	}

	public function testDetectsSampleRatioMismatch(): void
	{
		$calc = new FrequentistStatisticsCalculator();

		$balanced = $calc->checkSampleRatioMismatch([
			['exposures' => 505, 'weightBps' => 5000],
			['exposures' => 495, 'weightBps' => 5000],
		]);
		self::assertFalse($balanced['detected']);

		$skewed = $calc->checkSampleRatioMismatch([
			['exposures' => 700, 'weightBps' => 5000],
			['exposures' => 300, 'weightBps' => 5000],
			['exposures' => 0, 'weightBps' => 0],
		]);
		self::assertTrue($skewed['detected']);

		// 99% CI is wider than 90% CI
		$ci90 = $calc->compareVariant(['exposures' => 200, 'conversions' => 20], ['exposures' => 200, 'conversions' => 30], 100, 90);
		$ci99 = $calc->compareVariant(['exposures' => 200, 'conversions' => 20], ['exposures' => 200, 'conversions' => 30], 100, 99);
		self::assertGreaterThan(
			$ci90['variantCi']['high'] - $ci90['variantCi']['low'],
			$ci99['variantCi']['high'] - $ci99['variantCi']['low'],
		);
	}
}
