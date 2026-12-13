<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\EcommerceAdyen;

use iikiti\Extension\EcommerceAdyen\Gateway\AdyenSdkAdapter;
use iikiti\Extension\EcommerceAdyen\Webhook\AdyenWebhookSignatureVerifier;
use iikiti\Extension\EcommerceCore\Money\Money;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class AdyenWebhookAndAdapterTest extends TestCase
{
	public function testHandlesBooleanSuccessAndReplayWindow(): void
	{
		$hexKey = str_repeat('ab', 32);
		$now = time();
		$item = [
			'pspReference' => 'PSP123',
			'originalReference' => '',
			'merchantAccountCode' => 'TestMerchant',
			'merchantReference' => 'ORD-1',
			'amount' => ['value' => 1000, 'currency' => 'USD'],
			'eventCode' => 'AUTHORISATION',
			'success' => true,
			'eventDate' => gmdate('Y-m-d\TH:i:s\Z', $now),
		];
		$sig = AdyenWebhookSignatureVerifier::calculateNotificationHmac($hexKey, $item);
		self::assertNotNull($sig);
		$item['additionalData'] = ['hmacSignature' => $sig];

		$body = json_encode(['notificationItems' => [['NotificationRequestItem' => $item]]], JSON_THROW_ON_ERROR);
		$request = Request::create('/webhook', 'POST', [], [], [], [], $body);

		$verifier = new AdyenWebhookSignatureVerifier();
		self::assertTrue($verifier->verifyRequest($request, [$hexKey], $now));
		self::assertFalse($verifier->verifyRequest($request, [$hexKey], $now + 600));
	}

	public function testRejectsMaliciousLiveUrlPrefix(): void
	{
		$adapter = new AdyenSdkAdapter();
		$result = $adapter->authorize(
			credentials: [
				'environment' => 'live',
				'api_key' => 'test-key',
				'merchant_account' => 'TestMerchant',
				'live_url_prefix' => 'attacker.example/?#',
			],
			amount: Money::ofMinor(1000, 'USD'),
			idempotencyKey: 'idem-1',
		);

		self::assertSame('failed', $result['status']);
		self::assertStringContainsString('Invalid Adyen live_url_prefix', (string) $result['message']);
	}
}
