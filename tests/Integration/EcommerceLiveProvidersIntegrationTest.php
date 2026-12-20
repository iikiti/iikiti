<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use iikiti\Extension\EcommerceShipping\Service\ShippingRateResolver;
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierAdapterRegistry;
use iikiti\Extension\EcommerceShippingCarriers\Service\LiveCarrierRateService;
use iikiti\Extension\EcommerceTaxProviders\Service\LiveTaxAdapterRegistry;
use iikiti\Extension\EcommerceTaxProviders\Service\LiveTaxCalculator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EcommerceLiveProvidersIntegrationTest extends KernelTestCase
{
	public function testCarrierAndTaxServicesInstantiateWithoutCircularDi(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		$carrierRegistry = $container->get(CarrierAdapterRegistry::class);
		self::assertInstanceOf(CarrierAdapterRegistry::class, $carrierRegistry);
		self::assertGreaterThanOrEqual(7, count($carrierRegistry->all()));

		$liveCarrierRates = $container->get(LiveCarrierRateService::class);
		self::assertInstanceOf(LiveCarrierRateService::class, $liveCarrierRates);

		$shippingResolver = $container->get(ShippingRateResolver::class);
		self::assertInstanceOf(ShippingRateResolver::class, $shippingResolver);

		$taxRegistry = $container->get(LiveTaxAdapterRegistry::class);
		self::assertInstanceOf(LiveTaxAdapterRegistry::class, $taxRegistry);
		self::assertGreaterThanOrEqual(3, count($taxRegistry->all()));

		$liveTaxCalc = $container->get(LiveTaxCalculator::class);
		self::assertInstanceOf(LiveTaxCalculator::class, $liveTaxCalc);
		self::assertSame(200, $liveTaxCalc->getPriority());
	}
}
