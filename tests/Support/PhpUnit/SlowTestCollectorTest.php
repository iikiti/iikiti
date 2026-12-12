<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Support\PhpUnit;

use PHPUnit\Framework\TestCase;

final class SlowTestCollectorTest extends TestCase
{
	public function testCollectsOnlySlowNonExemptTestsSortedDescending(): void
	{
		$collector = new SlowTestCollector(thresholdMs: 1000.0, hookThresholdMs: 1000.0);

		$collector->recordTest('FastTest::testQuick', 250.0, []);
		$collector->recordTest('SlowTest::testMedium', 1200.5, ['integration']);
		$collector->recordTest('SlowTest::testSlowest', 3500.2, []);
		$collector->recordTest('ExemptTest::testAllowedSlow', 4200.0, ['slow']);

		$violations = $collector->violations();
		self::assertCount(2, $violations);
		self::assertSame('SlowTest::testSlowest', $violations[0]['id']);
		self::assertSame('test', $violations[0]['kind']);
		self::assertSame(3500.2, $violations[0]['durationMs']);
		self::assertSame('SlowTest::testMedium', $violations[1]['id']);
	}

	public function testCollectsSlowClassHooks(): void
	{
		$collector = new SlowTestCollector(thresholdMs: 1000.0, hookThresholdMs: 1000.0);

		$collector->recordHook('MyTest::setUpBeforeClass', 400.0);
		$collector->recordHook('HeavyTest::setUpBeforeClass', 1450.0);
		$collector->recordHook('HeavyTest::tearDownAfterClass', 1050.0);

		$violations = $collector->violations();
		self::assertCount(2, $violations);
		self::assertSame('HeavyTest::setUpBeforeClass', $violations[0]['id']);
		self::assertSame('hook', $violations[0]['kind']);
		self::assertSame('HeavyTest::tearDownAfterClass', $violations[1]['id']);
	}

	public function testFormatReportReturnsEmptyStringWhenNoViolations(): void
	{
		$collector = new SlowTestCollector(thresholdMs: 1000.0, hookThresholdMs: 1000.0);
		$collector->recordTest('FastTest::testOk', 50.0, []);

		self::assertSame('', $collector->formatReport());
	}

	public function testFormatReportIncludesThresholdAndEntries(): void
	{
		$collector = new SlowTestCollector(thresholdMs: 1000.0, hookThresholdMs: 1000.0);
		$collector->recordTest('AlphaTest::testSlow', 1500.0, []);
		$collector->recordHook('BetaTest::setUpBeforeClass', 2100.0);

		$report = $collector->formatReport();
		self::assertStringContainsString('Slow tests/hooks', $report);
		self::assertStringContainsString('2.100s [hook] BetaTest::setUpBeforeClass', $report);
		self::assertStringContainsString('1.500s [test] AlphaTest::testSlow', $report);
	}
}
