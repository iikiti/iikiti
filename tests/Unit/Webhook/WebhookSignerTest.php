<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Webhook;

use iikiti\Extension\Webhooks\Service\WebhookSigner;
use PHPUnit\Framework\TestCase;

final class WebhookSignerTest extends TestCase
{
	public function testBuildHeadersAndVerifySingleSecret(): void
	{
		$signer = new WebhookSigner();
		$secret = 'whsec_'.base64_encode(random_bytes(32));
		$body = '{"id":"msg_123","event":"content.published"}';
		$timestamp = 1764890000;

		$headers = $signer->buildHeaders('msg_123', $timestamp, $body, 'content.published', [$secret]);

		self::assertSame('msg_123', $headers['webhook-id']);
		self::assertSame((string) $timestamp, $headers['webhook-timestamp']);
		self::assertSame('content.published', $headers['X-Iikiti-Event']);
		self::assertStringStartsWith('v1,', $headers['webhook-signature']);

		self::assertTrue($signer->verify($body, 'msg_123', (string) $timestamp, $headers['webhook-signature'], $secret, 300, $timestamp + 10));
		self::assertFalse($signer->verify($body.'tampered', 'msg_123', (string) $timestamp, $headers['webhook-signature'], $secret, 300, $timestamp + 10));
		self::assertFalse($signer->verify($body, 'msg_123', (string) $timestamp, $headers['webhook-signature'], $secret, 300, $timestamp + 301));
	}

	public function testDualSecretRotationProducesVerifiableSignaturesForBothSecrets(): void
	{
		$signer = new WebhookSigner();
		$current = 'whsec_'.base64_encode(random_bytes(32));
		$previous = 'whsec_'.base64_encode(random_bytes(32));
		$body = '{"ok":true}';
		$ts = 1764890000;

		$headers = $signer->buildHeaders('msg_rot', $ts, $body, 'webhook.test', [$current, $previous]);
		$parts = explode(' ', $headers['webhook-signature']);
		self::assertCount(2, $parts);

		self::assertTrue($signer->verify($body, 'msg_rot', (string) $ts, $headers['webhook-signature'], $current, 300, $ts));
		self::assertTrue($signer->verify($body, 'msg_rot', (string) $ts, $headers['webhook-signature'], $previous, 300, $ts));
	}
}
