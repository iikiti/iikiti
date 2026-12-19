<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceSquare;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceSquare\Gateway\SquareSdkAdapterInterface;
use iikiti\Extension\EcommerceSquare\Terminal\SquareTerminalDriver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SquareTerminalDriverTest extends KernelTestCase
{
	public function testSquareTerminalFailsClosedWhenCredentialsMissing(): void
	{
		self::bootKernel();
		$sdk = $this->createMock(SquareSdkAdapterInterface::class);
		$sdk->expects(self::never())->method('createTerminalCheckout');
		$sdk->expects(self::never())->method('listTerminalDevices');

		/** @var \iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver $creds */
		$creds = self::getContainer()->get(\iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver::class);
		$driver = new SquareTerminalDriver($sdk, $creds);

		self::assertSame('square_terminal', $driver->getCode());
		self::assertSame([], $driver->listReaders(999999));

		$init = $driver->initiatePayment(999999, 'dev_1', Money::ofMinor(1500, 'USD'), 'idem_1');
		self::assertSame('failed', $init->state);
		self::assertNotNull($init->failureReason);
	}
}
