<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceBundles;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use iikiti\Extension\EcommerceBundles\Entity\BundleComponent;
use iikiti\Extension\EcommerceBundles\Entity\MerchandisingRule;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;
use iikiti\Extension\EcommerceBundles\Service\BundlePriceResolver;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;
use iikiti\Extension\EcommerceCore\Contract\CartDiscountLine;
use iikiti\Extension\EcommerceCore\Money\Money;
use PHPUnit\Framework\TestCase;

final class BundlePricingAndRulesTest extends TestCase
{
	public function testCartDiscountLineRejectsNegativeAmount(): void
	{
		$line = new CartDiscountLine('bundle_discount', 'Mix & Match Savings', 500, 'BND-1');
		self::assertSame(500, $line->amountMinor);

		$this->expectException(\InvalidArgumentException::class);
		new CartDiscountLine('bundle_discount', 'Invalid', -1);
	}

	public function testProductBundleValidatesTypeAndPricingMode(): void
	{
		$bundle = new ProductBundle(siteId: 1, productId: 10, variantId: 20, bundleType: ProductBundle::TYPE_MIX_AND_MATCH, pricingMode: ProductBundle::PRICING_COMPONENT_SUM_PERCENT_OFF);
		self::assertSame(ProductBundle::TYPE_MIX_AND_MATCH, $bundle->getBundleType());
		self::assertSame(ProductBundle::PRICING_COMPONENT_SUM_PERCENT_OFF, $bundle->getPricingMode());

		$this->expectException(\InvalidArgumentException::class);
		$bundle->setBundleType('invalid_type');
	}

	public function testMerchandisingRuleValidatesPlacementAndOfferType(): void
	{
		$rule = new MerchandisingRule(
			siteId: 1,
			name: 'Cart Accessories',
			placement: MerchandisingRule::PLACEMENT_POST_PURCHASE,
			offerType: MerchandisingRule::OFFER_UPSELL,
		);
		self::assertSame(MerchandisingRule::PLACEMENT_POST_PURCHASE, $rule->getPlacement());
		self::assertSame(MerchandisingRule::OFFER_UPSELL, $rule->getOfferType());

		$this->expectException(\InvalidArgumentException::class);
		$rule->setPlacement('sidebar');
	}

	public function testBundlePriceResolverReturnsNullForMixAndMatchAndComputesFixedKitDiscounts(): void
	{
		$mixBundle = new ProductBundle(1, 10, 20, ProductBundle::TYPE_MIX_AND_MATCH, ProductBundle::PRICING_COMPONENT_SUM_PERCENT_OFF);
		$bundleRepo = $this->createStub(EntityRepository::class);
		$bundleRepo->method('findOneBy')->willReturn($mixBundle);

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturnCallback(static fn (string $class) => $bundleRepo);

		$resolver = new BundlePriceResolver($em);
		self::assertSame(110, $resolver->getPriority());
		self::assertNull($resolver->resolveUnitPrice(1, 20, 1, 'USD'));

		// Fixed kit with 20% off component sum ($10.00 + $20.00 * 2 = $50.00 -> $40.00)
		$fixedBundle = new ProductBundle(1, 11, 21, ProductBundle::TYPE_FIXED_KIT, ProductBundle::PRICING_COMPONENT_SUM_PERCENT_OFF);
		$fixedBundle->setDiscountBps(2000);
		$refId = new \ReflectionProperty(ProductBundle::class, 'id');
		$refId->setValue($fixedBundle, 99);

		$comp1 = new BundleComponent(1, 99, 101, 1);
		$comp2 = new BundleComponent(1, 99, 102, 2);

		$v1 = new ProductVariant(1, 101, 'SKU-A', 1000, 'USD');
		$v2 = new ProductVariant(1, 102, 'SKU-B', 2000, 'USD');
		$vRef = new \ReflectionProperty(ProductVariant::class, 'id');
		$vRef->setValue($v1, 101);
		$vRef->setValue($v2, 102);

		$fixedRepo = $this->createStub(EntityRepository::class);
		$fixedRepo->method('findOneBy')->willReturn($fixedBundle);
		$compRepo = $this->createStub(EntityRepository::class);
		$compRepo->method('findBy')->willReturn([$comp1, $comp2]);
		$varRepo = $this->createStub(EntityRepository::class);
		$varRepo->method('findBy')->willReturn([$v1, $v2]);

		$em2 = $this->createStub(EntityManagerInterface::class);
		$em2->method('getRepository')->willReturnCallback(static function (string $class) use ($fixedRepo, $compRepo, $varRepo) {
			return match ($class) {
				ProductBundle::class => $fixedRepo,
				BundleComponent::class => $compRepo,
				ProductVariant::class => $varRepo,
				default => $fixedRepo,
			};
		});

		$resolver2 = new BundlePriceResolver($em2);
		$price = $resolver2->resolveUnitPrice(1, 21, 1, 'USD');
		self::assertInstanceOf(Money::class, $price);
		self::assertSame(4000, $price->amountMinor);

		// Fixed-off larger than component sum clamps at 0 (never negative)
		$fixedBundle->setPricingMode(ProductBundle::PRICING_COMPONENT_SUM_FIXED_OFF);
		$fixedBundle->setDiscountMinor(99999);
		$clamped = $resolver2->resolveUnitPrice(1, 21, 1, 'USD');
		self::assertInstanceOf(Money::class, $clamped);
		self::assertSame(0, $clamped->amountMinor);
	}
}
