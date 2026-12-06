<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use iikiti\CMS\Crypto\ApplicationKeyring;
use iikiti\Extension\Webhooks\Service\WebhookSigner;
use PHPUnit\Framework\TestCase;

final class SensitiveParameterRedactionTest extends TestCase
{
	public function testApplicationKeyringRedactsEncodedKeysInDeepestFrame(): void
	{
		$secretKey = 'not-valid-base64-secret-material-!!!';
		try {
			new readonly class(['k1' => $secretKey], 'k1') extends ApplicationKeyring {};
			self::fail('Expected InvalidArgumentException.');
		} catch (\InvalidArgumentException $e) {
			$trace = $e->getTrace();
			self::assertNotEmpty($trace);
			$frame = $trace[0];
			self::assertSame(ApplicationKeyring::class, $frame['class'] ?? null);
			self::assertSame('__construct', $frame['function']);
			if (isset($frame['args'][0])) {
				self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][0]);
			}
			self::assertNotEmpty(new \ReflectionMethod(ApplicationKeyring::class, '__construct')->getParameters()[0]->getAttributes(\SensitiveParameter::class));
			self::assertStringNotContainsString($secretKey, $e->getTraceAsString());
		}
	}

	public function testWebhookSignerRedactsSecretInDeepestDecodeFrame(): void
	{
		$signer = new WebhookSigner();
		$secret = 'whsec_!!!invalid-base64-secret!!!';
		try {
			$signer->buildHeaders('delivery-1', 1_700_000_000, '{"ok":true}', 'content.published', [$secret]);
			self::fail('Expected InvalidArgumentException.');
		} catch (\InvalidArgumentException $e) {
			$trace = $e->getTrace();
			self::assertNotEmpty($trace);
			$deepest = $trace[0];
			self::assertSame(WebhookSigner::class, $deepest['class'] ?? null);
			self::assertSame('decodeSecretKey', $deepest['function']);
			if (isset($deepest['args'][0])) {
				self::assertInstanceOf(\SensitiveParameterValue::class, $deepest['args'][0]);
			}
			self::assertNotEmpty(new \ReflectionMethod(WebhookSigner::class, 'decodeSecretKey')->getParameters()[0]->getAttributes(\SensitiveParameter::class));
			self::assertStringNotContainsString($secret, $e->getTraceAsString());
		}
	}
}
