<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\EcommerceSuite;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Service\OrderModificationPolicy;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceStripe\EcommerceStripeBundle;
use iikiti\Extension\EcommerceStripe\Security\StripeCspDirectiveContributor;
use iikiti\Extension\EcommerceStripe\Webhook\StripeWebhookSignatureVerifier;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionProrationService;
use PHPUnit\Framework\TestCase;

final class NextLayerServicesTest extends TestCase
{
	public function testStripeWebhookSignatureVerifierSupportsDualSecretsAndReplayWindow(): void
	{
		$verifier = new StripeWebhookSignatureVerifier();
		$body = '{"id":"evt_123","type":"payment_intent.succeeded"}';
		$now = 1_700_000_000;
		$secret = 'whsec_live_new';
		$sig = hash_hmac('sha256', $now.'.'.$body, $secret);
		$header = sprintf('t=%d,v1=%s', $now, $sig);

		self::assertTrue($verifier->verifyHeader($body, $header, ['whsec_live_old', $secret], $now));
		self::assertFalse($verifier->verifyHeader($body, $header, ['whsec_wrong'], $now));
		self::assertFalse($verifier->verifyHeader($body, $header, [$secret], $now + 600));
		self::assertFalse($verifier->verifyHeader($body, 'invalid_header', [$secret], $now));
	}

	public function testOrderModificationPolicyEnforcesWindowStateAndDigitalAntiAbuse(): void
	{
		$policy = new OrderModificationPolicy();
		$settings = new StoreSettings(1);
		$settings->setOrderModificationWindowMinutes(30);

		$order = new Order(1, 'ORD-2001', 'buyer@example.com', Money::ofMinor(5000, 'USD'), 10);
		$order->setState(Order::STATE_PAID);
		$within = $order->getCreatedAt()->modify('+10 minutes');
		$expired = $order->getCreatedAt()->modify('+31 minutes');

		// Address change allowed within window on paid order before packing
		self::assertTrue($policy->canModify($order, $settings, OrderModificationPolicy::ACTION_ADDRESS, false, false, false, $within));
		self::assertFalse($policy->canModify($order, $settings, OrderModificationPolicy::ACTION_ADDRESS, true, false, false, $within));
		self::assertFalse($policy->canModify($order, $settings, OrderModificationPolicy::ACTION_ADDRESS, false, false, false, $expired));

		// Payment change strictly blocked on paid orders (allowed on payment_failed)
		self::assertFalse($policy->canModify($order, $settings, OrderModificationPolicy::ACTION_PAYMENT, false, false, false, $within));
		$order->setState(Order::STATE_PAYMENT_FAILED);
		self::assertTrue($policy->canModify($order, $settings, OrderModificationPolicy::ACTION_PAYMENT, false, false, false, $within));

		// Digital self-cancel blocked by default and always blocked once downloaded
		$order->setState(Order::STATE_PAID);
		self::assertFalse($policy->canModify($order, $settings, OrderModificationPolicy::ACTION_CANCEL, false, true, false, $within));
		$settings->setAllowDigitalOrderSelfCancel(true);
		self::assertTrue($policy->canModify($order, $settings, OrderModificationPolicy::ACTION_CANCEL, false, true, false, $within));
		// Cross-tenant StoreSettings must fail closed
		$otherSiteSettings = new StoreSettings(999);
		self::assertFalse($policy->canModify($order, $otherSiteSettings, OrderModificationPolicy::ACTION_ADDRESS, false, false, false, $within));

		// Window = 0 disables modifications
		$settings->setOrderModificationWindowMinutes(0);
		self::assertFalse($policy->canModify($order, $settings, OrderModificationPolicy::ACTION_ADDRESS, false, false, false, $within));
	}

	public function testStripeCspDirectiveContributorFailsClosedWhenInactiveOrNoSite(): void
	{
		while (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			SiteRegistry::popSite();
		}

		$registry = new PluginRegistry([
			'iikiti-ecommerce-core' => ['manifest' => ['name' => 'Core', 'slug' => 'iikiti-ecommerce-core', 'namespace' => 'iikiti\\Extension\\EcommerceCore', 'bundle_class' => 'iikiti\\Extension\\EcommerceCore\\EcommerceCoreBundle', 'version' => '1.0.0', 'iikiti_version' => '^1.0',
				'primary_category' => 'testing.fixture', 'scope' => PluginManifest::SCOPE_SITE, 'activation_mode' => PluginManifest::ACTIVATION_OPT_IN], 'path' => '/tmp/core'],
			'iikiti-ecommerce-payments' => ['manifest' => ['name' => 'Payments', 'slug' => 'iikiti-ecommerce-payments', 'namespace' => 'iikiti\\Extension\\EcommercePayments', 'bundle_class' => 'iikiti\\Extension\\EcommercePayments\\EcommercePaymentsBundle', 'version' => '1.0.0', 'iikiti_version' => '^1.0',
				'primary_category' => 'testing.fixture', 'scope' => PluginManifest::SCOPE_SITE, 'activation_mode' => PluginManifest::ACTIVATION_OPT_IN, 'dependencies' => ['iikiti-ecommerce-core' => '^1.0']], 'path' => '/tmp/pay'],
			EcommerceStripeBundle::PLUGIN_SLUG => ['manifest' => ['name' => 'Stripe', 'slug' => EcommerceStripeBundle::PLUGIN_SLUG, 'namespace' => 'iikiti\\Extension\\EcommerceStripe', 'bundle_class' => EcommerceStripeBundle::class, 'version' => '1.0.0', 'iikiti_version' => '^1.0',
				'primary_category' => 'testing.fixture', 'scope' => PluginManifest::SCOPE_SITE, 'activation_mode' => PluginManifest::ACTIVATION_OPT_IN, 'dependencies' => ['iikiti-ecommerce-core' => '^1.0', 'iikiti-ecommerce-payments' => '^1.0']], 'path' => '/tmp/stripe'],
		]);
		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class));
		$contributor = new StripeCspDirectiveContributor($checker);

		// No site context -> fail closed
		self::assertSame([], $contributor->getDirectives('prod'));

		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, '1');
		$site->setConfiguration(new Configuration(['plugins' => ['active' => ['iikiti-ecommerce-core', 'iikiti-ecommerce-payments', EcommerceStripeBundle::PLUGIN_SLUG]]]));
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, true);
		SiteRegistry::pushSite($site);

		try {
			self::assertSame([
				'script-src' => ['https://js.stripe.com'],
				'frame-src' => ['https://js.stripe.com', 'https://hooks.stripe.com'],
				'connect-src' => ['https://api.stripe.com'],
			], new StripeCspDirectiveContributor($checker)->getDirectives('prod'));
		} finally {
			SiteRegistry::popSite();
		}
	}

	public function testSubscriptionProrationServiceExactMinorUnitMath(): void
	{
		$service = new SubscriptionProrationService();
		$start = new \DateTimeImmutable('2026-12-01T00:00:00Z');
		$end = new \DateTimeImmutable('2026-12-31T00:00:00Z');
		$midpoint = new \DateTimeImmutable('2026-12-16T00:00:00Z');

		// Upgrade from $10.00 to $30.00 at exact midpoint -> +$10.00 due now
		$upgrade = $service->calculateProration(Money::ofMinor(1000, 'USD'), Money::ofMinor(3000, 'USD'), $start, $end, $midpoint);
		self::assertSame(1000, $upgrade->amountMinor);

		// Downgrade from $30.00 to $10.00 at exact midpoint -> -$10.00 next-cycle credit
		$downgrade = $service->calculateProration(Money::ofMinor(3000, 'USD'), Money::ofMinor(1000, 'USD'), $start, $end, $midpoint);
		self::assertSame(-1000, $downgrade->amountMinor);
	}
}
