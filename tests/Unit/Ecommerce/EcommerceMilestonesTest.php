<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Ecommerce;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCheckout\Service\DompdfInvoiceRenderer;
use iikiti\Extension\EcommerceCheckout\Service\TwigHtmlInvoiceRenderer;
use iikiti\Extension\EcommerceCore\Contract\TaxRateRecord;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceInventory\Service\InventoryAllocator;
use iikiti\Extension\EcommercePromotions\Entity\CouponCode;
use iikiti\Extension\EcommercePromotions\Service\CouponEligibilityEvaluator;
use iikiti\Extension\EcommercePromotions\Service\CouponEvaluationContext;
use iikiti\Extension\EcommercePromotions\Service\CouponPatternMatcher;
use iikiti\Extension\EcommercePromotions\Service\CouponRestrictionExpressionValidator;
use iikiti\Extension\EcommerceShipping\Calculator\FreeShippingCalculator;
use iikiti\Extension\EcommerceShipping\Calculator\SubtotalTierCalculator;
use iikiti\Extension\EcommerceShipping\Entity\ShippingZone;
use iikiti\Extension\EcommerceShipping\Service\ShippingZoneResolver;
use iikiti\Extension\EcommerceTax\Entity\TaxJurisdictionRate;
use iikiti\Extension\EcommerceTax\Service\LayeredJurisdictionTaxCalculator;
use PHPUnit\Framework\TestCase;

final class EcommerceMilestonesTest extends TestCase
{
	public function testCouponPatternMatcherEmailAndPhone(): void
	{
		$matcher = new CouponPatternMatcher();

		self::assertTrue($matcher->matchesEmailExact('Alice@Acme.com ', 'alice@acme.com'));
		self::assertTrue($matcher->matchesEmailDomain('alice@acme.com', '@acme.com'));
		self::assertTrue($matcher->matchesEmailDomain('alice@acme.com', '*@acme.com'));
		// Must never match a lookalike suffix domain.
		self::assertFalse($matcher->matchesEmailDomain('alice@evilacme.com', '@acme.com'));

		self::assertTrue($matcher->matchesPhoneExact('+1 (512) 555-1234', '+15125551234'));
		self::assertTrue($matcher->matchesPhonePrefix('+15125551234', '+1512*'));
		self::assertTrue($matcher->matchesPhoneSuffix('+15125551234', '*1234'));
		// Fewer than 4 digits on wildcard must fail closed.
		self::assertFalse($matcher->matchesPhonePrefix('+15125551234', '+15*'));
		self::assertFalse($matcher->matchesPhoneSuffix('+15125551234', '*34'));
	}

	public function testCouponAstAndOrEvaluationAndAuthGate(): void
	{
		$validator = new CouponRestrictionExpressionValidator();
		$evaluator = new CouponEligibilityEvaluator($validator, new CouponPatternMatcher());

		$coupon = new CouponCode(1, 10, 'VIP20');
		$coupon->setRestrictionExpressionJson([
			'type' => 'group',
			'operator' => 'OR',
			'children' => [
				['type' => 'condition', 'field' => 'email', 'operator' => 'domain_equals', 'value' => '@acme.com'],
				[
					'type' => 'group',
					'operator' => 'AND',
					'children' => [
						['type' => 'condition', 'field' => 'user_group', 'operator' => 'equals', 'value' => 42],
						['type' => 'condition', 'field' => 'cart_subtotal', 'operator' => 'gte', 'value' => 10000],
					],
				],
			],
		]);

		// Guest fails closed when requireAuthenticatedIdentity is true (default).
		$guestCtx = new CouponEvaluationContext(1, false, null, [], 'alice@acme.com', null, 5000, 1);
		self::assertFalse($evaluator->isEligible($coupon, $guestCtx));

		// Authenticated @acme.com user passes OR branch 1.
		$acmeCtx = new CouponEvaluationContext(1, true, 7, [], 'alice@acme.com', null, 5000, 1);
		self::assertTrue($evaluator->isEligible($coupon, $acmeCtx));

		// Authenticated group 42 with subtotal >= 10000 passes OR branch 2.
		$vipCtx = new CouponEvaluationContext(1, true, 8, [42], 'bob@other.com', null, 15000, 2);
		self::assertTrue($evaluator->isEligible($coupon, $vipCtx));

		// Group 42 with low subtotal fails.
		$lowVipCtx = new CouponEvaluationContext(1, true, 8, [42], 'bob@other.com', null, 5000, 1);
		self::assertFalse($evaluator->isEligible($coupon, $lowVipCtx));
	}

	public function testShippingZoneSpecificityAndCalculators(): void
	{
		$fallback = new ShippingZone(1, 'row', 'Rest of World')->setIsFallback(true);
		$us = new ShippingZone(1, 'us', 'United States')->setCountriesJson(['US']);
		$tx = new ShippingZone(1, 'us-tx', 'Texas')->setCountriesJson(['US'])->setStatesJson(['US' => ['TX']]);
		$austin = new ShippingZone(1, 'us-tx-787', 'Austin')->setCountriesJson(['US'])->setPostalPrefixesJson(['787']);

		$resolver = new ShippingZoneResolver();
		$zones = [$fallback, $us, $tx, $austin];

		self::assertSame($austin, $resolver->resolve($zones, 'us', 'tx', '78701-1234'));
		self::assertSame($tx, $resolver->resolve($zones, 'US', 'TX', '75201'));
		self::assertSame($us, $resolver->resolve($zones, 'US', 'CA', '90210'));
		self::assertSame($fallback, $resolver->resolve($zones, 'JP', '13', '100-0001'));

		$freeCalc = new FreeShippingCalculator();
		self::assertSame(0, $freeCalc->calculate(500, 1, 'USD', ['min_subtotal_minor' => 5000, 'cart_subtotal_minor' => 6000, 'fallback_amount_minor' => 999])->amountMinor);
		self::assertSame(999, $freeCalc->calculate(500, 1, 'USD', ['min_subtotal_minor' => 5000, 'cart_subtotal_minor' => 3000, 'fallback_amount_minor' => 999])->amountMinor);

		$tierCalc = new SubtotalTierCalculator();
		$tiers = ['tiers' => [['min_subtotal_minor' => 0, 'max_subtotal_minor' => 4999, 'amount_minor' => 800], ['min_subtotal_minor' => 5000, 'amount_minor' => 400]], 'cart_subtotal_minor' => 7500];
		self::assertSame(400, $tierCalc->calculate(500, 2, 'USD', $tiers)->amountMinor);
	}

	public function testLayeredJurisdictionTaxCalculatorAdditiveAndCompound(): void
	{
		$em = self::createStub(EntityManagerInterface::class);
		$calc = new LayeredJurisdictionTaxCalculator($em);

		$national = new TaxJurisdictionRate(1, 'manual', 'standard', TaxRateRecord::LEVEL_NATIONAL, 'CA', null, null, 50000, false, 1, 'GST 5%');
		$regional = new TaxJurisdictionRate(1, 'manual', 'standard', TaxRateRecord::LEVEL_REGIONAL, 'CA', 'QC', null, 99750, true, 2, 'QST 9.975% (compound)');

		// $100.00 subtotal: GST = $5.00 (500 minor); compound QST on $105.00 = $10.47375 -> 1047 minor; total = 1547 minor.
		$result = $calc->computeFromRates(Money::ofMinor(10000, 'CAD'), [$national, $regional], false);
		self::assertSame(1547, $result['totalTax']->amountMinor);
		self::assertCount(2, $result['lines']);

		// Tax-inclusive compound extraction: gross $115.47 (11547 minor) extracts net $100.00 + tax $15.47.
		$inclusiveResult = $calc->computeFromRates(Money::ofMinor(11547, 'CAD'), [$national, $regional], true);
		self::assertSame(1547, $inclusiveResult['totalTax']->amountMinor);
	}

	public function testCouponRestrictionExpressionValidatorBounds(): void
	{
		$validator = new CouponRestrictionExpressionValidator();

		// Valid nested depth 2
		$stats = $validator->validate([
			'type' => 'group',
			'operator' => 'AND',
			'children' => [
				['type' => 'condition', 'field' => 'first_order', 'operator' => 'equals', 'value' => true],
				['type' => 'condition', 'field' => 'cart_subtotal', 'operator' => 'gte', 'value' => 5000],
			],
		]);
		self::assertSame(3, $stats['nodeCount']);
		self::assertSame(1, $stats['identityLeafCount']);
		self::assertTrue($stats['hasIdentityLeaf']);

		// Depth > 4 must throw
		$this->expectException(\InvalidArgumentException::class);
		$validator->validate([
			'type' => 'group',
			'operator' => 'AND',
			'children' => [[
				'type' => 'group',
				'operator' => 'AND',
				'children' => [[
					'type' => 'group',
					'operator' => 'AND',
					'children' => [[
						'type' => 'group',
						'operator' => 'AND',
						'children' => [
							['type' => 'condition', 'field' => 'cart_subtotal', 'operator' => 'gte', 'value' => 100],
						],
					]],
				]],
			]],
		]);
	}

	public function testFreeShippingFailsClosedWhenSubtotalMissing(): void
	{
		$calc = new FreeShippingCalculator();
		// When min_subtotal_minor is configured and cart_subtotal_minor is omitted, must return fallback (not free).
		self::assertSame(999, $calc->calculate(500, 1, 'USD', ['min_subtotal_minor' => 5000, 'fallback_amount_minor' => 999])->amountMinor);
	}

	public function testInventoryAllocatorSingleWarehouseFirstAndSplitFallback(): void
	{
		$allocator = new InventoryAllocator();
		$candidates = [
			['warehouseId' => 1, 'priority' => 10, 'available' => 4],
			['warehouseId' => 2, 'priority' => 5, 'available' => 8],
		];

		// Single warehouse #2 can fulfill 6 units on its own.
		self::assertSame([['warehouseId' => 2, 'quantity' => 6]], $allocator->allocate($candidates, 6));

		// 10 units requires splitting across #1 (priority 10, 4 units) and #2 (priority 5, 6 units).
		self::assertSame(
			[['warehouseId' => 1, 'quantity' => 4], ['warehouseId' => 2, 'quantity' => 6]],
			$allocator->allocate($candidates, 10),
		);
	}

	public function testDompdfInvoiceRendererFallbackWhenDompdfAbsent(): void
	{
		$htmlRenderer = new TwigHtmlInvoiceRenderer();
		$pdfRenderer = new DompdfInvoiceRenderer($htmlRenderer);

		if (class_exists('Dompdf\\Dompdf')) {
			self::assertSame('pdf', $pdfRenderer->getFormat());
			self::assertSame('application/pdf', $pdfRenderer->getMimeType());
			self::assertStringStartsWith('%PDF-', $pdfRenderer->render(['order_number' => 'ORD-1001', 'invoice_number' => 'INV-1001', 'total' => '25.00 USD']));
		} else {
			self::assertSame($htmlRenderer->getFormat(), $pdfRenderer->getFormat());
			self::assertSame($htmlRenderer->getMimeType(), $pdfRenderer->getMimeType());
			self::assertStringContainsString('ORD-1001', $pdfRenderer->render(['order_number' => 'ORD-1001', 'invoice_number' => 'INV-1001', 'total' => '25.00 USD']));
		}
	}
}
