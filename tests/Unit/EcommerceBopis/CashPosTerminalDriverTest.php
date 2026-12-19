<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceBopis;

use iikiti\Extension\EcommerceBopis\Pos\CashPosTerminalDriver;
use iikiti\Extension\EcommerceCore\Money\Money;
use PHPUnit\Framework\TestCase;

final class CashPosTerminalDriverTest extends TestCase
{
	public function testExactAndOverpaidCashTendersSucceedWithChange(): void
	{
		$driver = new CashPosTerminalDriver();
		self::assertSame('cash', $driver->getCode());

		$exact = $driver->initiatePayment(1, 'cash_drawer', Money::ofMinor(2500, 'USD'), 'idem_1', ['cash_tendered_minor' => 2500]);
		self::assertSame('succeeded', $exact->state);
		self::assertSame(0, $exact->cashChangeMinor);
		self::assertNotNull($exact->externalCheckoutId);

		$over = $driver->initiatePayment(1, 'cash_drawer', Money::ofMinor(2500, 'USD'), 'idem_2', ['cash_tendered_minor' => 3000]);
		self::assertSame('succeeded', $over->state);
		self::assertSame(500, $over->cashChangeMinor);
	}

	public function testUnderpaidCashTenderFails(): void
	{
		$driver = new CashPosTerminalDriver();
		$result = $driver->initiatePayment(1, 'cash_drawer', Money::ofMinor(2500, 'USD'), 'idem_3', ['cash_tendered_minor' => 2000]);
		self::assertSame('failed', $result->state);
		self::assertNotNull($result->failureReason);
	}
}
