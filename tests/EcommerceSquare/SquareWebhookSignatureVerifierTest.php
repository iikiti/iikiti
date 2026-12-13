<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\EcommerceSquare;

use iikiti\Extension\EcommerceSquare\Webhook\SquareWebhookSignatureVerifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class SquareWebhookSignatureVerifierTest extends TestCase
{
	public function testVerifiesCanonicalUrlAndReplayWindow(): void
	{
		$secret = 'sq-secret-key';
		$canonicalUrl = 'https://shop.example.com/api/ecommerce/v1/webhooks/square';
		$now = time();
		$body = json_encode([
			'event_id' => 'evt-1',
			'type' => 'payment.completed',
			'created_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
		], JSON_THROW_ON_ERROR);
		$sig = base64_encode(hash_hmac('sha256', $canonicalUrl.$body, $secret, true));

		$request = Request::create('http://internal.local/api/ecommerce/v1/webhooks/square', 'POST', [], [], [], [], $body);
		$request->headers->set('x-square-hmacsha256-signature', $sig);

		$verifier = new SquareWebhookSignatureVerifier($canonicalUrl);
		self::assertTrue($verifier->verifyRequest($request, [$secret], $now));
		self::assertFalse($verifier->verifyRequest($request, [$secret], $now + 600));
	}
}
