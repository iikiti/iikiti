<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceSubscriptions;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\SecretSiteKey;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\CMS\Secrets\SiteMasterKeyManager;
use iikiti\Extension\EcommerceAdyen\Gateway\AdyenPaymentMethodUpdater;
use iikiti\Extension\EcommerceAdyen\Gateway\AdyenSdkAdapterInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver;
use iikiti\Extension\EcommercePayments\Controller\Api\PaymentWebhookController;
use iikiti\Extension\EcommercePayments\Event\PaymentWebhookReceivedEvent;
use iikiti\Extension\EcommercePayments\Service\PaymentGatewayRegistry;
use iikiti\Extension\EcommercePayPal\Gateway\PayPalPaymentMethodUpdater;
use iikiti\Extension\EcommercePayPal\Gateway\PayPalSdkAdapterInterface;
use iikiti\Extension\EcommerceSquare\Gateway\SquarePaymentMethodUpdater;
use iikiti\Extension\EcommerceSquare\Gateway\SquareSdkAdapterInterface;
use iikiti\Extension\EcommerceStripe\Config\StripeCredentialResolver;
use iikiti\Extension\EcommerceStripe\Gateway\StripePaymentGateway;
use iikiti\Extension\EcommerceStripe\Gateway\StripePaymentMethodUpdater;
use iikiti\Extension\EcommerceSubscriptions\EventSubscriber\SubscriptionWebhookSubscriber;
use iikiti\Extension\EcommerceSubscriptions\Service\DeclineClassifier;
use iikiti\Extension\EcommerceSubscriptions\Service\DunningScheduleResolver;
use iikiti\Extension\EcommerceSubscriptions\Service\SmartRetryScheduler;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionCardUpdateService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionCardUpdateTokenService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionDunningService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionEntitlementService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionPeriodCalculator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class PaymentGatewayCardUpdatersTest extends TestCase
{
	public function testStripeUpdaterCreatesCustomerUsesProperQuerySeparatorAndVerifiesOwnership(): void
	{
		$requests = [];
		$client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
			$requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
			if ('POST' === $method && str_ends_with($url, '/customers')) {
				return new MockResponse((string) json_encode(['id' => 'cus_lazy_123']));
			}
			if ('POST' === $method && str_ends_with($url, '/checkout/sessions')) {
				return new MockResponse((string) json_encode([
					'id' => 'cs_test_abc',
					'url' => 'https://checkout.stripe.com/c/pay/cs_test_abc',
				]));
			}
			if ('GET' === $method && str_contains($url, '/checkout/sessions/cs_test_abc')) {
				return new MockResponse((string) json_encode([
					'id' => 'cs_test_abc',
					'mode' => 'setup',
					'status' => 'complete',
					'customer' => 'cus_lazy_123',
					'metadata' => ['iikiti_site_id' => '1', 'iikiti_user_id' => '42'],
					'setup_intent' => ['status' => 'succeeded', 'payment_method' => 'pm_new_999'],
				]));
			}

			return new MockResponse('{}', ['http_code' => 404]);
		});

		$resolver = new StripeCredentialResolver(envSecretKey: 'sk_test_dummy');
		$updater = new StripePaymentMethodUpdater($client, $resolver);

		$session = $updater->createUpdateSession(
			siteId: 1,
			userId: 42,
			externalSubscriptionId: 'sub_1',
			returnUrl: 'https://shop.example.com/account/subscriptions?card_update_sub=7',
			cancelUrl: 'https://shop.example.com/account/subscriptions',
		);

		self::assertSame('cus_lazy_123', $session['externalCustomerId'] ?? null);
		self::assertSame('cs_test_abc', $session['sessionId']);
		self::assertStringContainsString('card_update_sub=7&session_id={CHECKOUT_SESSION_ID}', urldecode((string) ($requests[1]['options']['body'] ?? '')));

		$confirm = $updater->confirmUpdateSession(1, 42, 'cs_test_abc', 'cus_lazy_123');
		self::assertSame('updated', $confirm['status']);
		self::assertSame('pm_new_999', $confirm['paymentMethodTokenRef']);

		// Ownership mismatch fails closed.
		$wrongCustomer = $updater->confirmUpdateSession(1, 42, 'cs_test_abc', 'cus_other');
		self::assertSame('failed', $wrongCustomer['status']);

		$wrongUser = $updater->confirmUpdateSession(1, 99, 'cs_test_abc', 'cus_lazy_123');
		self::assertSame('failed', $wrongUser['status']);

		// Invalid session ID rejected before network call.
		self::assertSame('failed', $updater->confirmUpdateSession(1, 42, '../evil')['status']);
	}

	public function testStripeUpdaterReturnsLazyCustomerIdEvenWhenSessionCreationFails(): void
	{
		$client = new MockHttpClient(static function (string $method, string $url): MockResponse {
			if (str_ends_with($url, '/customers')) {
				return new MockResponse((string) json_encode(['id' => 'cus_kept_1']));
			}

			return new MockResponse((string) json_encode(['error' => ['message' => 'Session boom']]), ['http_code' => 500]);
		});

		$updater = new StripePaymentMethodUpdater($client, new StripeCredentialResolver(envSecretKey: 'sk_test_dummy'));
		$res = $updater->createUpdateSession(1, 7, null, 'https://shop.example.com/r?card_update_sub=1', 'https://shop.example.com/c');

		self::assertNull($res['redirectUrl']);
		self::assertSame('cus_kept_1', $res['externalCustomerId'] ?? null);
	}

	public function testStripeChargeOffSessionPassesCustomerAndDeclineCode(): void
	{
		$capturedBody = '';
		$client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedBody): MockResponse {
			$capturedBody = (string) ($options['body'] ?? '');

			return new MockResponse((string) json_encode([
				'error' => ['decline_code' => 'insufficient_funds', 'message' => 'Insufficient funds'],
			]), ['http_code' => 402]);
		});

		$gateway = new StripePaymentGateway($client, new StripeCredentialResolver(envSecretKey: 'sk_test_dummy'));
		$res = $gateway->chargeOffSession(1, 'pm_1', new Money(2900, 'USD'), 'idem_1', 'cus_attach_1');

		self::assertStringContainsString('customer=cus_attach_1', $capturedBody);
		self::assertSame('failed', $res['status']);
		self::assertSame('insufficient_funds', $res['declineCode'] ?? null);
	}

	public function testAdyenUpdaterDerivesShopperReferencePassesCurrencyAndRejectsInsecureRedirect(): void
	{
		$credsResolver = $this->createGatewayCredentialResolver(2, 'adyen', ['merchant_account' => 'TestMerchant', 'api_key' => 'k']);
		$capturedCurrency = '';
		$capturedShopper = '';

		$adapter = $this->createStub(AdyenSdkAdapterInterface::class);
		$adapter->method('createUpdateSession')->willReturnCallback(static function (array $creds, string $shopper, string $currency) use (&$capturedCurrency, &$capturedShopper): array {
			$capturedShopper = $shopper;
			$capturedCurrency = $currency;

			return [
				'redirectUrl' => 'http://insecure.example.com/session',
				'sessionId' => 'CS12345678',
				'externalCustomerId' => $shopper,
				'error' => null,
			];
		});
		$adapter->method('getSessionResult')->willReturn([
			'status' => 'updated',
			'paymentMethodTokenRef' => 'adyen_tok_1',
			'externalCustomerId' => 'site:2:user:15',
			'error' => null,
		]);

		$updater = new AdyenPaymentMethodUpdater($credsResolver, $adapter);
		$res = $updater->createUpdateSession(2, 15, null, 'https://shop.example.com/ret?card_update_sub=3', 'https://shop.example.com/c', null, 'EUR');

		self::assertSame('site:2:user:15', $capturedShopper);
		self::assertSame('EUR', $capturedCurrency);
		self::assertNull($res['redirectUrl']); // HTTP rejected fail-closed!
		self::assertSame('site:2:user:15', $res['externalCustomerId'] ?? null);

		$confirm = $updater->confirmUpdateSession(2, 15, 'CS12345678');
		self::assertSame('updated', $confirm['status']);
		self::assertSame('adyen_tok_1', $confirm['paymentMethodTokenRef']);
	}

	public function testPayPalUpdaterUsesDeterministicVaultRequestId(): void
	{
		$credsResolver = $this->createGatewayCredentialResolver(1, 'paypal', ['client_id' => 'cid', 'client_secret' => 'sec']);
		$keys = [];

		$adapter = $this->createStub(PayPalSdkAdapterInterface::class);
		$adapter->method('createPaymentTokenFromSetupToken')->willReturnCallback(static function (array $creds, string $setupId, ?string $cust, string $idem) use (&$keys): array {
			$keys[] = $idem;

			return ['status' => 'updated', 'paymentMethodTokenRef' => 'pp_vault_1', 'externalCustomerId' => $cust, 'error' => null];
		});

		$updater = new PayPalPaymentMethodUpdater($credsResolver, $adapter);
		$updater->confirmUpdateSession(1, 5, 'SETUP_TOKEN_ABC', 'pp_cust_1');
		$updater->confirmUpdateSession(1, 5, 'SETUP_TOKEN_ABC', 'pp_cust_1');

		self::assertCount(2, $keys);
		self::assertSame($keys[0], $keys[1]);
		self::assertStringStartsWith('pp_vault_', $keys[0]);
	}

	public function testSquareUpdaterExposesPublicConfigOnlyAndPersistsLazyCustomerOnCardFailure(): void
	{
		$credsResolver = $this->createGatewayCredentialResolver(1, 'square', [
			'access_token' => 'TOP_SECRET_SQUARE_TOKEN',
			'application_id' => 'sq0idp-public',
			'location_id' => 'LOC_123',
			'environment' => 'sandbox',
		]);

		$adapter = $this->createStub(SquareSdkAdapterInterface::class);
		$adapter->method('createCustomer')->willReturn(['status' => 'created', 'customerId' => 'SQ_CUST_99', 'error' => null]);
		$adapter->method('createCardFromNonce')->willReturn(['status' => 'failed', 'cardId' => null, 'customerId' => null, 'error' => 'Declined']);

		$updater = new SquarePaymentMethodUpdater($credsResolver, $adapter);
		self::assertFalse($updater->supportsHostedUpdateSession());

		$cfg = $updater->getClientConfig(1);
		self::assertSame(['environment' => 'sandbox', 'applicationId' => 'sq0idp-public', 'locationId' => 'LOC_123'], $cfg);
		self::assertArrayNotHasKey('access_token', $cfg);

		$res = $updater->saveCardFromNonce(1, 7, 'cnon:card-nonce-ok', null, str_repeat('k', 80));
		self::assertSame('failed', $res['status']);
		self::assertSame('SQ_CUST_99', $res['externalCustomerId'] ?? null);

		self::assertSame('failed', $updater->saveCardFromNonce(1, 7, 'bad nonce!', 'SQ_CUST_99', 'k')['status']);
	}

	public function testExtractSafeSummaryCoversAllGatewaysAndOmitsPaymentMethodTokenRef(): void
	{
		$stripe = PaymentWebhookController::extractSafeSummary([
			'data' => [
				'object' => [
					'id' => 'cs_live_123',
					'mode' => 'setup',
					'customer' => 'cus_1',
					'payment_method' => 'pm_secret_should_not_appear',
					'customer_email' => 'pii@example.com',
				],
			],
		]);
		self::assertSame('cs_live_123', $stripe['hostedSessionId'] ?? null);
		self::assertSame('setup', $stripe['mode'] ?? null);
		self::assertSame('cus_1', $stripe['externalCustomerId'] ?? null);
		self::assertArrayNotHasKey('paymentMethodTokenRef', $stripe);

		$adyen = PaymentWebhookController::extractSafeSummary([
			'pspReference' => 'PSP1',
			'merchantReference' => 'cardupd_site1_ref',
			'success' => 'true',
			'additionalData' => ['shopperReference' => 'site:1:user:2'],
		], 'adyen', 'AUTHORISATION');
		self::assertSame('true', $adyen['success'] ?? null);
		self::assertSame('cardupd_site1_ref', $adyen['merchantReference'] ?? null);
		self::assertArrayNotHasKey('hostedSessionId', $adyen);
		self::assertSame('site:1:user:2', $adyen['externalCustomerId'] ?? null);

		$paypal = PaymentWebhookController::extractSafeSummary([
			'event_type' => 'VAULT.APPROVAL-TOKEN.CREATED',
			'resource' => [
				'id' => 'SETUP_TOK_PP_99',
				'customer' => ['id' => 'PP_CUST_1'],
			],
		], 'paypal', 'VAULT.APPROVAL-TOKEN.CREATED');
		self::assertSame('SETUP_TOK_PP_99', $paypal['hostedSessionId'] ?? null);
		self::assertSame('PP_CUST_1', $paypal['externalCustomerId'] ?? null);
	}

	public function testRedirectHostAllowlistsRejectUntrustedHttpsHosts(): void
	{
		// Stripe rejects non-checkout.stripe.com redirect URL.
		$stripeClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
			if (str_ends_with($url, '/customers')) {
				return new MockResponse((string) json_encode(['id' => 'cus_1']));
			}

			return new MockResponse((string) json_encode([
				'id' => 'cs_evil',
				'url' => 'https://evil.example.com/phish',
			]));
		});
		$stripeUpdater = new StripePaymentMethodUpdater($stripeClient, new StripeCredentialResolver(envSecretKey: 'sk_test_dummy'));
		$stripeRes = $stripeUpdater->createUpdateSession(1, 7, null, 'https://shop.example.com/r', 'https://shop.example.com/c', 'cus_1');
		self::assertNull($stripeRes['redirectUrl']);

		// Adyen rejects non-adyen.com redirect URL, accepts *.adyen.com and forwards merchantReference + sessionResult.
		$adyenCreds = $this->createGatewayCredentialResolver(2, 'adyen', ['merchant_account' => 'M', 'api_key' => 'k']);
		$capturedSessionResult = null;
		$adyenAdapter = $this->createStub(AdyenSdkAdapterInterface::class);
		$adyenAdapter->method('createUpdateSession')->willReturn([
			'redirectUrl' => 'https://evil.example.com/adyen',
			'sessionId' => 'CS_1',
			'merchantReference' => 'mref_1',
			'externalCustomerId' => 'site:2:user:5',
			'error' => null,
		]);
		$adyenAdapter->method('getSessionResult')->willReturnCallback(static function (array $creds, string $sessionId, ?string $expectedShopper, ?string $sessionResult) use (&$capturedSessionResult): array {
			$capturedSessionResult = $sessionResult;

			return ['status' => 'updated', 'paymentMethodTokenRef' => 'tok_ok', 'externalCustomerId' => 'site:2:user:5', 'error' => null];
		});
		$adyenUpdater = new AdyenPaymentMethodUpdater($adyenCreds, $adyenAdapter);
		$adyenRes = $adyenUpdater->createUpdateSession(2, 5, null, 'https://shop.example.com/r', 'https://shop.example.com/c');
		self::assertNull($adyenRes['redirectUrl']);
		self::assertStringStartsWith('adyen_upd_2_5_', (string) ($adyenRes['merchantReference'] ?? ''));
		$adyenConfirm = $adyenUpdater->confirmUpdateSession(2, 5, 'CS_ADYEN_12345', 'site:2:user:5', 'RES_XYZ');
		self::assertSame('updated', $adyenConfirm['status']);
		self::assertSame('RES_XYZ', $capturedSessionResult);

		// PayPal rejects non-paypal.com redirect URL.
		$ppCreds = $this->createGatewayCredentialResolver(3, 'paypal', ['client_id' => 'c', 'client_secret' => 's']);
		$ppAdapter = $this->createStub(PayPalSdkAdapterInterface::class);
		$ppAdapter->method('createVaultSetupToken')->willReturn([
			'redirectUrl' => 'https://evil.example.com/paypal',
			'sessionId' => 'SETUP_1',
			'externalCustomerId' => null,
			'error' => null,
		]);
		$ppUpdater = new PayPalPaymentMethodUpdater($ppCreds, $ppAdapter);
		self::assertNull($ppUpdater->createUpdateSession(3, 5, null, 'https://shop.example.com/r', 'https://shop.example.com/c')['redirectUrl']);
	}

	public function testAdyenWebhookMatchesByMerchantReferenceAndForwardsHostedSessionId(): void
	{
		$token = new \iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionCardUpdateToken(
			siteId: 1,
			subscriptionId: 50,
			userId: 9,
			tokenHash: str_repeat('a', 64),
			expiresAt: new \DateTimeImmutable('+1 hour'),
		);
		new \ReflectionProperty(\iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionCardUpdateToken::class, 'id')->setValue($token, 77);
		$token->setHostedSessionId('CS_REAL_SESSION');
		$token->setMerchantReference('mref_adyen_50');

		$sub = new \iikiti\Extension\EcommerceSubscriptions\Entity\Subscription(1, 9, 3, 'adyen', new \DateTimeImmutable('-1 month'), new \DateTimeImmutable('-1 day'));
		new \ReflectionProperty(\iikiti\Extension\EcommerceSubscriptions\Entity\Subscription::class, 'id')->setValue($sub, 50);

		$tokRepo = $this->createStub(EntityRepository::class);
		$tokRepo->method('findOneBy')->willReturnCallback(static function (array $criteria) use ($token) {
			return ($criteria['merchantReference'] ?? null) === 'mref_adyen_50' ? $token : null;
		});
		$subRepo = $this->createStub(EntityRepository::class);
		$subRepo->method('findOneBy')->willReturn($sub);

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturnCallback(static fn (string $class) => \iikiti\Extension\EcommerceSubscriptions\Entity\Subscription::class === $class ? $subRepo : $tokRepo);

		$confirmedSession = null;
		$updater = $this->createStub(\iikiti\Extension\EcommercePayments\Contract\PaymentMethodUpdaterInterface::class);
		$updater->method('getCode')->willReturn('adyen');
		$updater->method('supportsHostedUpdateSession')->willReturn(true);
		$updater->method('confirmUpdateSession')->willReturnCallback(static function (int $siteId, int $userId, string $sessionId) use (&$confirmedSession): array {
			$confirmedSession = $sessionId;

			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'externalCustomerId' => null, 'error' => 'Not finalized'];
		});

		$registry = new PaymentGatewayRegistry(updaters: [$updater]);
		$tokenService = new SubscriptionCardUpdateTokenService($em, 'test-secret');
		$dunning = new SubscriptionDunningService(
			$em,
			$this->createStub(WorkflowInterface::class),
			new DunningScheduleResolver($em),
			new SmartRetryScheduler(),
			new DeclineClassifier(),
			new SubscriptionPeriodCalculator(),
			new SubscriptionEntitlementService($em),
			$tokenService,
			$registry,
			$this->createStub(AuditRecorder::class),
			$this->createStub(EventDispatcherInterface::class),
		);
		$cardUpdate = new SubscriptionCardUpdateService(
			$em,
			$dunning,
			$this->createStub(AuditRecorder::class),
		);

		$subscriber = new SubscriptionWebhookSubscriber($em, $dunning, $registry, $tokenService, $cardUpdate);
		$subscriber->onWebhookReceived(new PaymentWebhookReceivedEvent(
			1,
			'adyen',
			'evt_adyen_1',
			'AUTHORISATION',
			['success' => 'true', 'merchantReference' => 'mref_adyen_50'],
		));

		self::assertSame('CS_REAL_SESSION', $confirmedSession);
	}

	public function testWebhookSubscriberIgnoresNonSetupStripeAndSquareCardCreated(): void
	{
		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::never())->method('getRepository');

		$registry = new PaymentGatewayRegistry();
		$tokenService = new SubscriptionCardUpdateTokenService($em, 'test-secret');
		$dunning = new SubscriptionDunningService(
			$em,
			$this->createStub(WorkflowInterface::class),
			new DunningScheduleResolver($em),
			new SmartRetryScheduler(),
			new DeclineClassifier(),
			new SubscriptionPeriodCalculator(),
			new SubscriptionEntitlementService($em),
			$tokenService,
			$registry,
			$this->createStub(AuditRecorder::class),
			$this->createStub(EventDispatcherInterface::class),
		);
		$cardUpdate = new SubscriptionCardUpdateService(
			$em,
			$dunning,
			$this->createStub(AuditRecorder::class),
		);

		$subscriber = new SubscriptionWebhookSubscriber($em, $dunning, $registry, $tokenService, $cardUpdate);

		$subscriber->onWebhookReceived(new PaymentWebhookReceivedEvent(1, 'stripe', 'e1', 'checkout.session.completed', ['mode' => 'payment', 'hostedSessionId' => 'cs_pay_1']));
		$subscriber->onWebhookReceived(new PaymentWebhookReceivedEvent(1, 'stripe', 'e2', 'setup_intent.succeeded', ['gatewayReference' => 'seti_1']));
		$subscriber->onWebhookReceived(new PaymentWebhookReceivedEvent(1, 'square', 'e3', 'card.created', ['externalCustomerId' => 'SQ_CUST_1']));
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function createGatewayCredentialResolver(int $siteId, string $gatewayCode, array $credentials): GatewayCredentialResolver
	{
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, $siteId);
		$site->setProperties(new ArrayCollection());

		$storedKeys = [];
		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('find')->willReturnCallback(static function (string $class, mixed $id) use (&$storedKeys): ?SecretSiteKey {
			return SecretSiteKey::class === $class ? ($storedKeys[(string) $id] ?? null) : null;
		});
		$em->method('persist')->willReturnCallback(static function (object $entity) use (&$storedKeys): void {
			if ($entity instanceof SecretSiteKey) {
				$storedKeys[$entity->getScopeKey()] = $entity;
			}
		});
		$em->method('getReference')->willReturn($site);

		$keyring = new SecretsKeyring(['k1' => base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES))], 'k1');
		$secrets = new SecretsApi(new SiteMasterKeyManager($em, $keyring));
		$secrets->set($site, sprintf('ecommerce_api_secret_%s', $gatewayCode), $credentials);

		$sites = $this->createStub(SiteRepository::class);
		$sites->method('find')->willReturn($site);

		return new GatewayCredentialResolver($sites, $secrets);
	}
}
