<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\EcommerceSuite;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceAdyen\Gateway\AdyenPaymentGateway;
use iikiti\Extension\EcommerceAdyen\Gateway\AdyenSdkAdapterInterface;
use iikiti\Extension\EcommerceAdyen\Security\AdyenCspDirectiveContributor;
use iikiti\Extension\EcommerceAdyen\Webhook\AdyenWebhookNormalizer;
use iikiti\Extension\EcommerceAdyen\Webhook\AdyenWebhookSignatureVerifier;
use iikiti\Extension\EcommerceCatalog\Service\ProductJsonLdBuilder;
use iikiti\Extension\EcommerceCore\Contract\ProductJsonLdContributorInterface;
use iikiti\Extension\EcommerceCore\Event\StockAvailabilityChangedEvent;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceGiftCards\Entity\GiftCard;
use iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use iikiti\Extension\EcommercePayPal\Gateway\PayPalPaymentGateway;
use iikiti\Extension\EcommercePayPal\Gateway\PayPalSdkAdapterInterface;
use iikiti\Extension\EcommercePayPal\Security\PayPalCspDirectiveContributor;
use iikiti\Extension\EcommercePayPal\Webhook\PayPalWebhookNormalizer;
use iikiti\Extension\EcommercePayPal\Webhook\PayPalWebhookSignatureVerifier;
use iikiti\Extension\EcommerceReviews\Entity\ProductRatingSummary;
use iikiti\Extension\EcommerceReviews\Entity\ProductReviewMeta;
use iikiti\Extension\EcommerceSquare\Gateway\SquarePaymentGateway;
use iikiti\Extension\EcommerceSquare\Gateway\SquareSdkAdapterInterface;
use iikiti\Extension\EcommerceSquare\Security\SquareCspDirectiveContributor;
use iikiti\Extension\EcommerceSquare\Webhook\SquareWebhookNormalizer;
use iikiti\Extension\EcommerceSquare\Webhook\SquareWebhookSignatureVerifier;
use iikiti\Extension\EcommerceWishlists\EventListener\StockRestockedListener;
use iikiti\Extension\EcommerceWishlists\Message\DispatchBackInStockAlertsMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class RetentionAndPaymentSuiteTest extends TestCase
{
	public function testGiftCardDebitCreditAndDepletion(): void
	{
		$card = new GiftCard(1, str_repeat('a', 64), 'WXYZ', 'USD', 5000);
		self::assertTrue($card->isRedeemable());
		$card->debit(2000);
		self::assertSame(3000, $card->getBalanceMinor());
		self::assertSame(GiftCard::STATUS_ACTIVE, $card->getStatus());

		$card->debit(3000);
		self::assertSame(0, $card->getBalanceMinor());
		self::assertSame(GiftCard::STATUS_DEPLETED, $card->getStatus());
		self::assertFalse($card->isRedeemable());

		$card->credit(1000);
		self::assertSame(1000, $card->getBalanceMinor());
		self::assertSame(GiftCard::STATUS_ACTIVE, $card->getStatus());
	}

	public function testProductReviewRatingBoundsAndSummaryCalculation(): void
	{
		$meta = new ProductReviewMeta(1, 10, 20, str_repeat('b', 64), 5, 'Great!', true, 99);
		self::assertSame(5, $meta->getRating());
		self::assertTrue($meta->isVerifiedBuyer());

		$summary = new ProductRatingSummary(1, 20);
		$summary->updateStats(2, 1, 9, ['1' => 0, '2' => 0, '3' => 0, '4' => 1, '5' => 1]);
		self::assertSame('4.50', $summary->getAverageRating());
		self::assertSame(2, $summary->getApprovedCount());

		$this->expectException(\InvalidArgumentException::class);
		new ProductReviewMeta(1, 11, 20, str_repeat('c', 64), 6);
	}

	public function testProductJsonLdBuilderEscapesScriptTagBreakout(): void
	{
		$contributor = new class implements ProductJsonLdContributorInterface {
			#[\Override]
			public function contribute(int $siteId, int $productId, array $schema): array
			{
				$schema['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => '4.80', 'reviewCount' => 12];

				return $schema;
			}
		};

		$builder = new ProductJsonLdBuilder([$contributor]);
		$schema = $builder->build(1, 20, ['title' => '</script><script>alert(1)</script>', 'baseCurrency' => 'USD'], [
			['sku' => 'SKU-1', 'priceMinor' => 1999, 'inStock' => true],
		]);
		$encoded = $builder->encode($schema);

		self::assertStringNotContainsString('</script>', $encoded);
		self::assertSame('4.80', $schema['aggregateRating']['ratingValue']);
	}

	public function testStockRestockedListenerDispatchesOnlyOnZeroToPositiveTransition(): void
	{
		$dispatched = [];
		$bus = new class($dispatched) implements MessageBusInterface {
			/** @param list<object> $dispatched */
			public function __construct(public array &$dispatched)
			{
			}

			#[\Override]
			public function dispatch(object $message, array $stamps = []): Envelope
			{
				$this->dispatched[] = $message;

				return new Envelope($message, $stamps);
			}
		};

		$listener = new StockRestockedListener($bus);
		$listener(new StockAvailabilityChangedEvent(1, 55, 2, 10, 'manual_adjustment'));
		self::assertCount(0, $dispatched);

		$listener(new StockAvailabilityChangedEvent(1, 55, 0, 5, 'manual_adjustment'));
		self::assertCount(1, $dispatched);
		self::assertInstanceOf(DispatchBackInStockAlertsMessage::class, $dispatched[0]);
		self::assertSame(55, $dispatched[0]->variantId);
	}

	public function testPayPalWebhookRejectsNonPayPalCertUrlSsrfAndNormalizesEvent(): void
	{
		$privKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($privKey);
		$csr = openssl_csr_new(['commonName' => 'api-m.paypal.com'], $privKey);
		self::assertNotFalse($csr);
		$x509 = openssl_csr_sign($csr, null, $privKey, 1);
		self::assertNotFalse($x509);
		$certPem = '';
		openssl_x509_export($x509, $certPem);

		$fetcher = self::createStub(\iikiti\Extension\EcommercePayPal\Webhook\PayPalCertFetcherInterface::class);
		$fetcher->method('fetchPem')->willReturn($certPem);

		$verifier = new PayPalWebhookSignatureVerifier($fetcher);
		self::assertTrue($verifier->isAllowedCertUrl('https://api-m.paypal.com/v1/notifications/certs/CERT-123'));
		self::assertFalse($verifier->isAllowedCertUrl('https://evil.example.com/cert.pem'));
		self::assertFalse($verifier->isAllowedCertUrl('http://api-m.paypal.com/cert.pem'));

		$now = time();
		$timeStr = gmdate('Y-m-d\TH:i:s\Z', $now);
		$body = json_encode(['id' => 'WH-123', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED'], JSON_THROW_ON_ERROR);
		$secret = 'wh_secret_1';
		openssl_sign(sprintf('tx-1|%s|%s|%u', $timeStr, $secret, crc32($body)), $rawSig, $privKey, OPENSSL_ALGO_SHA256);
		$sig = base64_encode($rawSig);

		$req = Request::create('/api/ecommerce/webhooks/payment/paypal', 'POST', [], [], [], [
			'HTTP_PAYPAL_TRANSMISSION_ID' => 'tx-1',
			'HTTP_PAYPAL_TRANSMISSION_TIME' => $timeStr,
			'HTTP_PAYPAL_CERT_URL' => 'https://api-m.paypal.com/v1/notifications/certs/CERT-1',
			'HTTP_PAYPAL_AUTH_ALGO' => 'SHA256withRSA',
			'HTTP_PAYPAL_TRANSMISSION_SIG' => $sig,
		], $body);

		self::assertTrue($verifier->verifyRequest($req, ['old_secret', $secret], $now));
		self::assertFalse($verifier->verifyRequest($req, [$secret], $now + 600));

		$normalizer = new PayPalWebhookNormalizer();
		$batch = $normalizer->normalize($req);
		self::assertNotNull($batch);
		self::assertCount(1, $batch->events);
		self::assertSame('WH-123', $batch->events[0]->externalEventId);
		self::assertSame('PAYMENT.CAPTURE.COMPLETED', $batch->events[0]->eventType);
	}

	public function testAdyenWebhookVerifiesAllBatchItemsAndReturnsAcceptedAck(): void
	{
		$hmacKey = bin2hex(random_bytes(32));

		$item1 = [
			'pspReference' => 'PSP1',
			'originalReference' => '',
			'merchantAccountCode' => 'TestMerchant',
			'merchantReference' => 'ORD-1',
			'amount' => ['value' => 1000, 'currency' => 'USD'],
			'eventCode' => 'AUTHORISATION',
			'success' => 'true',
		];
		$item1['additionalData'] = ['hmacSignature' => AdyenWebhookSignatureVerifier::calculateNotificationHmac($hmacKey, $item1)];

		$item2 = [
			'pspReference' => 'PSP2',
			'originalReference' => 'PSP1',
			'merchantAccountCode' => 'TestMerchant',
			'merchantReference' => 'ORD-1',
			'amount' => ['value' => 1000, 'currency' => 'USD'],
			'eventCode' => 'CAPTURE',
			'success' => 'true',
		];
		$item2['additionalData'] = ['hmacSignature' => AdyenWebhookSignatureVerifier::calculateNotificationHmac($hmacKey, $item2)];

		$body = json_encode([
			'notificationItems' => [
				['NotificationRequestItem' => $item1],
				['NotificationRequestItem' => $item2],
			],
		], JSON_THROW_ON_ERROR);

		$req = Request::create('/api/ecommerce/webhooks/payment/adyen', 'POST', [], [], [], [], $body);
		$verifier = new AdyenWebhookSignatureVerifier();
		self::assertTrue($verifier->verifyRequest($req, ['deadbeef', $hmacKey]));

		$normalizer = new AdyenWebhookNormalizer();
		$batch = $normalizer->normalize($req);
		self::assertNotNull($batch);
		self::assertCount(2, $batch->events);
		self::assertSame('[accepted]', $batch->ackBody);
		self::assertSame(200, $batch->ackStatus);
	}

	public function testSquareWebhookVerificationAndNormalization(): void
	{
		$url = 'https://shop.example.com/api/ecommerce/webhooks/payment/square';
		$body = json_encode(['event_id' => 'sq_evt_1', 'type' => 'payment.completed'], JSON_THROW_ON_ERROR);
		$secret = 'sq_webhook_secret';
		$sig = base64_encode(hash_hmac('sha256', $url.$body, $secret, true));

		$req = Request::create($url, 'POST', [], [], [], [
			'HTTP_X_SQUARE_HMACSHA256_SIGNATURE' => $sig,
		], $body);

		$verifier = new SquareWebhookSignatureVerifier();
		self::assertTrue($verifier->verifyRequest($req, ['old', $secret]));
		self::assertFalse($verifier->verifyRequest($req, ['wrong']));

		$normalizer = new SquareWebhookNormalizer();
		$batch = $normalizer->normalize($req);
		self::assertNotNull($batch);
		self::assertCount(1, $batch->events);
		self::assertSame('sq_evt_1', $batch->events[0]->externalEventId);
	}

	public function testGatewayCspContributorsFailClosedWithoutSiteContext(): void
	{
		/** @var PluginActivationChecker $checker */
		$checker = (new \ReflectionClass(PluginActivationChecker::class))->newInstanceWithoutConstructor();
		self::assertSame([], (new PayPalCspDirectiveContributor($checker))->getDirectives('prod'));
		self::assertSame([], (new AdyenCspDirectiveContributor($checker))->getDirectives('prod'));
		self::assertSame([], (new SquareCspDirectiveContributor($checker))->getDirectives('prod'));
	}

	public function testPaymentGatewaysAuthorizeViaMockedSdkAdapters(): void
	{
		/** @var GatewayCredentialResolver $resolver */
		$resolver = (new \ReflectionClass(GatewayCredentialResolver::class))->newInstanceWithoutConstructor();
		$tx = new PaymentTransaction(1, 10, 'paypal', 'idem-1', Money::ofMinor(2500, 'USD'));

		$ppAdapter = self::createStub(PayPalSdkAdapterInterface::class);
		$ppAdapter->method('authorize')->willReturn(['status' => 'authorized', 'reference' => 'PP-1', 'message' => null]);
		$pp = new PayPalPaymentGateway($resolver, $ppAdapter);
		$res = $pp->authorize($tx, ['credentials' => ['client_id' => 'cid', 'client_secret' => 'sec']]);
		self::assertSame('authorized', $res['status']);

		$adyenAdapter = self::createStub(AdyenSdkAdapterInterface::class);
		$adyenAdapter->method('authorize')->willReturn(['status' => 'authorized', 'reference' => 'ADY-1', 'message' => null]);
		$adyen = new AdyenPaymentGateway($resolver, $adyenAdapter);
		$res2 = $adyen->authorize($tx, ['credentials' => ['api_key' => 'k', 'merchant_account' => 'm']]);
		self::assertSame('authorized', $res2['status']);

		$sqAdapter = self::createStub(SquareSdkAdapterInterface::class);
		$sqAdapter->method('authorize')->willReturn(['status' => 'authorized', 'reference' => 'SQ-1', 'message' => null]);
		$sq = new SquarePaymentGateway($resolver, $sqAdapter);
		$res3 = $sq->authorize($tx, ['credentials' => ['access_token' => 'tok']]);
		self::assertSame('authorized', $res3['status']);
	}
}
