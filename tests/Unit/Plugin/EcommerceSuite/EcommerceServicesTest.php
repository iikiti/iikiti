<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\EcommerceSuite;

use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Service\GuestOrderAccessGuard;
use iikiti\Extension\EcommerceCheckout\Service\TwigHtmlInvoiceRenderer;
use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Service\PaymentWebhookVerifier;
use iikiti\Extension\EcommercePromotions\Action\OrderPercentageDiscountAction;
use iikiti\Extension\EcommercePromotions\Rule\CartSubtotalRule;
use iikiti\Extension\EcommerceShipping\Calculator\FlatRateCalculator;
use iikiti\Extension\EcommerceShipping\Calculator\WeightTierCalculator;
use PHPUnit\Framework\TestCase;

final class EcommerceServicesTest extends TestCase
{
	public function testPromotionsRuleAndPercentageDiscount(): void
	{
		$cart = self::createStub(PriceableCartInterface::class);
		$cart->method('getSubtotal')->willReturn(Money::ofMinor(10000, 'USD'));
		$cart->method('getCurrencyCode')->willReturn('USD');

		$rule = new CartSubtotalRule();
		self::assertTrue($rule->isEligible($cart, ['min_amount_minor' => 5000]));
		self::assertFalse($rule->isEligible($cart, ['min_amount_minor' => 15000]));

		$action = new OrderPercentageDiscountAction();
		self::assertSame(1500, $action->calculateDiscount($cart, ['percentage' => 15])->amountMinor);
		// Tiny percentage must not fail due to scientific notation
		self::assertSame(0, $action->calculateDiscount($cart, ['percentage' => 0.001])->amountMinor);
		self::assertFalse($rule->isEligible($cart, ['min_amount_minor' => 5000, 'currency' => 'EUR']));
	}

	public function testPaymentWebhookVerifierEnforcesHmacAndReplayWindow(): void
	{
		$verifier = new PaymentWebhookVerifier();
		$secret = 'whsec_test_secret_123';
		$payload = '{"event":"payment.captured","id":"evt_1"}';
		$now = 1_700_000_000;
		$validSig = hash_hmac('sha256', $now.'.'.$payload, $secret);

		self::assertTrue($verifier->verify($payload, $validSig, $now, $secret, $now));
		self::assertTrue($verifier->verify($payload, $validSig, $now, ['old_secret', $secret], $now));
		self::assertFalse($verifier->verify($payload, 'bad_sig', $now, $secret, $now));
		self::assertFalse($verifier->verify($payload, $validSig, $now - 600, $secret, $now));
		self::assertFalse($verifier->verify($payload, $validSig, 0, $secret, $now));
		self::assertFalse($verifier->verify($payload, $validSig, $now, '   ', $now));
	}

	public function testShippingCalculators(): void
	{
		$flat = new FlatRateCalculator();
		self::assertSame(599, $flat->calculate(500, 3, 'USD', ['amount_minor' => 599])->amountMinor);
		self::assertSame(1797, $flat->calculate(500, 3, 'USD', ['amount_minor' => 599, 'per_item' => true])->amountMinor);

		$weight = new WeightTierCalculator();
		$config = [
			'tiers' => [
				['max_grams' => 500, 'amount_minor' => 499],
				['max_grams' => 2000, 'amount_minor' => 999],
			],
			'fallback_amount_minor' => 1999,
		];
		self::assertSame(499, $weight->calculate(300, 1, 'USD', $config)->amountMinor);
		self::assertSame(999, $weight->calculate(1500, 2, 'USD', $config)->amountMinor);
		self::assertSame(1999, $weight->calculate(5000, 4, 'USD', $config)->amountMinor);
	}

	public function testGuestOrderAccessGuardAndInvoiceRenderer(): void
	{
		$guard = new GuestOrderAccessGuard();
		$token = $guard->mintToken();
		$now = new \DateTimeImmutable('2026-12-06T12:00:00Z');
		$order = new Order(1, 'ORD-1001', 'guest@example.com', Money::ofMinor(2500, 'USD'));
		$order->setGuestAccessTokenHash($guard->hashToken($token), $now->modify('+1 hour'));

		self::assertTrue($guard->canAccess($order, 1, null, $token, $now));
		self::assertFalse($guard->canAccess($order, 1, null, $token, $now->modify('+2 hours')));
		self::assertFalse($guard->canAccess($order, 2, null, $token, $now));
		self::assertFalse($guard->canAccess($order, 0, null, $token, $now));
		self::assertFalse($guard->canAccess($order, 1, null, 'wrong-token', $now));
		self::assertFalse($guard->canAccess($order, 1, null, null, $now));

		$userOrder = new Order(1, 'ORD-1002', 'user@example.com', Money::ofMinor(2500, 'USD'), 42);
		$userOrder->setGuestAccessTokenHash($guard->hashToken($token), $now->modify('+1 hour'));
		self::assertTrue($guard->canAccess($userOrder, 1, 42, null, $now));
		self::assertFalse($guard->canAccess($userOrder, 1, null, $token, $now));

		$renderer = new TwigHtmlInvoiceRenderer();
		$html = $renderer->render([
			'invoice_number' => 'INV-1001',
			'order_number' => 'ORD-1001',
			'total_formatted' => '$25.00',
		]);
		self::assertStringContainsString('INV-1001', $html);
		self::assertStringContainsString('ORD-1001', $html);
	}
}
