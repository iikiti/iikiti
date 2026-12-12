<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\DesignTokens;

use iikiti\Extension\DesignTokens\Model\DesignTokenDefaults;
use iikiti\Extension\DesignTokens\Service\WcagContrastChecker;
use PHPUnit\Framework\TestCase;

final class WcagContrastCheckerTest extends TestCase
{
	public function testDefaultsPassWcagAa(): void
	{
		$checker = new WcagContrastChecker();
		$report = $checker->evaluate(DesignTokenDefaults::defaults());

		self::assertTrue($report->passingAa, 'Forma-2026 default tokens must pass WCAG AA.');
		self::assertSame([], $report->failures);
		self::assertEqualsWithDelta(21.0, WcagContrastChecker::contrastRatio('#000000', '#ffffff'), 0.01);
	}

	public function testDetectsLowContrastFailures(): void
	{
		$tokens = DesignTokenDefaults::defaults();
		$tokens['semantic']['light']['text'] = '#dddddd';
		$tokens['semantic']['light']['bg'] = '#ffffff';

		$checker = new WcagContrastChecker();
		$report = $checker->evaluate($tokens);

		self::assertFalse($report->passingAa);
		self::assertNotEmpty($report->failures);
	}
}
