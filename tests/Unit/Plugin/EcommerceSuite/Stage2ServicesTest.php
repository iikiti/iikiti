<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\EcommerceSuite;

use iikiti\Extension\EcommerceCheckout\Service\JurisdictionTaxCalculator;
use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use iikiti\Extension\EcommercePayments\Gateway\ManualPaymentGateway;
use iikiti\Extension\EcommercePayments\Gateway\TestSandboxGateway;
use iikiti\Extension\EcommercePromotions\Action\OrderPercentageDiscountAction;
use iikiti\Extension\EcommercePromotions\Rule\CartSubtotalRule;
use iikiti\Extension\EcommercePromotions\Service\PricingEngine;
use PHPUnit\Framework\TestCase;

final class Stage2ServicesTest extends TestCase
{
	public function testManualAndSandboxPaymentGateways(): void
	{
		$tx = new PaymentTransaction(1, 100, 'manual', 'idem-1', Money::ofMinor(4999, 'USD'));
		$manual = new ManualPaymentGateway();
		self::assertSame(PaymentTransaction::STATE_AUTHORIZED, $manual->authorize($tx)['status']);
		self::assertSame(PaymentTransaction::STATE_CAPTURED, $manual->capture($tx)['status']);
		self::assertSame(PaymentTransaction::STATE_REFUNDED, $manual->refund($tx, Money::ofMinor(1000, 'USD'), 'ref-1')['status']);

		$sandbox = new TestSandboxGateway('test');
		self::assertSame(PaymentTransaction::STATE_AUTHORIZED, $sandbox->authorize($tx)['status']);
		self::assertSame(PaymentTransaction::STATE_FAILED, $sandbox->authorize($tx, ['simulate_decline' => true])['status']);

		$prodSandbox = new TestSandboxGateway('prod');
		$this->expectException(\LogicException::class);
		$prodSandbox->authorize($tx);
	}

	public function testPricingEngineEvaluatesPriorityAndExclusivity(): void
	{
		$cart = self::createStub(PriceableCartInterface::class);
		$cart->method('getSubtotal')->willReturn(Money::ofMinor(10000, 'USD'));
		$cart->method('getCurrencyCode')->willReturn('USD');

		$engine = new PricingEngine(
			[new CartSubtotalRule()],
			[new OrderPercentageDiscountAction()],
		);

		$result = $engine->evaluatePromotions($cart, [
			[
				'name' => 'VIP 20% Exclusive',
				'priority' => 10,
				'exclusive' => true,
				'rules' => [['type' => 'cart_subtotal', 'config' => ['min_amount_minor' => 5000]]],
				'actions' => [['type' => 'order_percentage_discount', 'config' => ['percentage' => 20]]],
			],
			[
				'name' => 'Stackable 10%',
				'priority' => 5,
				'exclusive' => false,
				'rules' => [['type' => 'cart_subtotal', 'config' => ['min_amount_minor' => 1000]]],
				'actions' => [['type' => 'order_percentage_discount', 'config' => ['percentage' => 10]]],
			],
		]);

		self::assertSame(2000, $result['totalDiscount']->amountMinor);
		self::assertCount(1, $result['applied']);
		self::assertSame('VIP 20% Exclusive', $result['applied'][0]['name']);
	}

	public function testJurisdictionTaxCalculatorExclusiveAndInclusive(): void
	{
		$cart = self::createStub(PriceableCartInterface::class);
		$cart->method('getSubtotal')->willReturn(Money::ofMinor(10000, 'USD'));
		$cart->method('getCurrencyCode')->willReturn('USD');

		$calc = new JurisdictionTaxCalculator(['US' => '0.0825', 'DE' => '0.19']);
		self::assertTrue($calc->supports(1, ['country' => 'US']));
		self::assertFalse($calc->supports(1, ['country' => 'FR']));

		$excl = $calc->calculate($cart, ['country' => 'US'], false);
		self::assertSame(825, $excl['totalTax']->amountMinor);

		$incl = $calc->calculate($cart, ['country' => 'DE'], true);
		// 10000 * (0.19 / 1.19) = 1596.6386... -> 1597
		self::assertSame(1597, $incl['totalTax']->amountMinor);
	}
}
