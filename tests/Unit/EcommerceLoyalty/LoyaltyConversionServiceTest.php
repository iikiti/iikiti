<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceLoyalty;

use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyConversionService;
use PHPUnit\Framework\TestCase;

final class LoyaltyConversionServiceTest extends TestCase
{
	public function testBaseEarnPointsUsdAndJpy(): void
	{
		// USD (2 decimals): $12.50 (1250 minor) at 100 pts/$1 = 1250 pts
		self::assertSame(1250, LoyaltyConversionService::computeBaseEarnPoints(1250, 2, 100));
		// USD (2 decimals): $12.50 at 10 pts/$1 = 125 pts
		self::assertSame(125, LoyaltyConversionService::computeBaseEarnPoints(1250, 2, 10));
		// JPY (0 decimals): ¥500 at 2 pts/¥1 = 1000 pts
		self::assertSame(1000, LoyaltyConversionService::computeBaseEarnPoints(500, 0, 2));
		// Non-positive returns 0
		self::assertSame(0, LoyaltyConversionService::computeBaseEarnPoints(0, 2, 100));
		self::assertSame(0, LoyaltyConversionService::computeBaseEarnPoints(-500, 2, 100));
	}

	public function testApplyMultiplierBpsFloorsCleanly(): void
	{
		self::assertSame(100, LoyaltyConversionService::applyMultiplierBps(100, 10000));
		self::assertSame(150, LoyaltyConversionService::applyMultiplierBps(100, 15000));
		self::assertSame(133, LoyaltyConversionService::applyMultiplierBps(89, 15000));
		self::assertSame(0, LoyaltyConversionService::applyMultiplierBps(0, 20000));
	}

	public function testRedeemBaseMinorConversion(): void
	{
		// 500 pts at 100 pts/$1 = $5.00 (500 minor)
		self::assertSame(500, LoyaltyConversionService::computeRedeemBaseMinor(500, 2, 100));
		// 250 pts at 100 pts/$1 = $2.50 (250 minor)
		self::assertSame(250, LoyaltyConversionService::computeRedeemBaseMinor(250, 2, 100));
		// JPY (0 decimals): 500 pts at 10 pts/¥1 = ¥50
		self::assertSame(50, LoyaltyConversionService::computeRedeemBaseMinor(500, 0, 10));
	}

	public function testMaxRedeemableMinorCap(): void
	{
		self::assertSame(1000, LoyaltyConversionService::computeMaxRedeemableMinor(1000, 100));
		self::assertSame(500, LoyaltyConversionService::computeMaxRedeemableMinor(1000, 50));
		self::assertSame(329, LoyaltyConversionService::computeMaxRedeemableMinor(999, 33));
		self::assertSame(0, LoyaltyConversionService::computeMaxRedeemableMinor(0, 50));
	}

	public function testIntegerOverflowThrowsInvalidArgumentException(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		LoyaltyConversionService::computeBaseEarnPoints(\PHP_INT_MAX, 2, 100);
	}

	public function testNegativeRedeemCapOverflowThrows(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		LoyaltyConversionService::computeMaxRedeemableMinor(\PHP_INT_MAX, 50);
	}
}
