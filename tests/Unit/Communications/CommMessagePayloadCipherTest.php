<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Communications;

use iikiti\Extension\Communications\Service\CommMessagePayloadCipher;
use iikiti\Extension\Communications\Service\EmailResendService;
use PHPUnit\Framework\TestCase;

final class CommMessagePayloadCipherTest extends TestCase
{
	public function testRoundTripPreservesUtf8AndRegularAndInlineAttachments(): void
	{
		$cipher = new CommMessagePayloadCipher('test-app-secret-key-material-32bytes');
		$payload = [
			'textBody' => 'Héllo 世界 🚀 plain text body',
			'htmlBody' => '<p>Héllo <strong>世界</strong> 🚀 <img src="cid:logo-1" /></p>',
			'headers' => ['X-Custom' => 'Café'],
			'attachments' => [
				[
					'filename' => 'résumé.pdf',
					'contentType' => 'application/pdf',
					'bodyBase64' => base64_encode('%PDF-1.4 binary bytes'),
					'disposition' => 'attachment',
					'contentId' => null,
				],
				[
					'filename' => 'logo.png',
					'contentType' => 'image/png',
					'bodyBase64' => base64_encode("\x89PNG\r\n\x1a\n"),
					'disposition' => 'inline',
					'contentId' => 'logo-1',
				],
			],
		];

		$encrypted = $cipher->encrypt(42, 99, $payload);
		self::assertStringNotContainsString('Héllo', $encrypted);
		self::assertStringNotContainsString('résumé.pdf', $encrypted);

		$decrypted = $cipher->decrypt(42, 99, $encrypted);
		self::assertSame($payload, $decrypted);
	}

	public function testDecryptFailsWhenAssociatedDataDiffers(): void
	{
		$cipher = new CommMessagePayloadCipher('test-app-secret-key-material-32bytes');
		$encrypted = $cipher->encrypt(1, 10, [
			'textBody' => 'hi',
			'htmlBody' => null,
			'headers' => [],
			'attachments' => [],
		]);

		$this->expectException(\UnexpectedValueException::class);
		$cipher->decrypt(2, 10, $encrypted);
	}

	public function testEncryptFailsClosedWhenSecretIsEmpty(): void
	{
		$cipher = new CommMessagePayloadCipher('');

		$this->expectException(\RuntimeException::class);
		$cipher->encrypt(1, 1, [
			'textBody' => 'hi',
			'htmlBody' => null,
			'headers' => [],
			'attachments' => [],
		]);
	}

	public function testFailureTriggerRecursionGuardAndErrorClassification(): void
	{
		self::assertTrue(EmailResendService::shouldSuppressFailureTrigger('comm.failure_alert', []));
		self::assertTrue(EmailResendService::shouldSuppressFailureTrigger('pipeline.notify', []));
		self::assertTrue(EmailResendService::shouldSuppressFailureTrigger('forms.submission', ['X-Iikiti-Pipeline-Alert' => '1']));
		self::assertFalse(EmailResendService::shouldSuppressFailureTrigger('security.login_alert', []));
		self::assertFalse(EmailResendService::shouldSuppressFailureTrigger('ecommerce.stock_alert', []));

		self::assertSame('timeout', EmailResendService::classifyErrorCode(new \RuntimeException('Connection timed out')));
		self::assertSame('rate_limited', EmailResendService::classifyErrorCode(new \RuntimeException('HTTP 429 rate limit')));
		self::assertSame('auth_error', EmailResendService::classifyErrorCode(new \RuntimeException('HTTP 401 unauthorized')));
		self::assertSame('connection_error', EmailResendService::classifyErrorCode(new \RuntimeException('Could not resolve host')));
		self::assertSame('delivery_error', EmailResendService::classifyErrorCode(new \RuntimeException('Unknown error')));
	}

	public function testConnectorErrorSanitizerRedactsDsnsAuthHeadersAndProviderKeys(): void
	{
		$raw = 'Failed smtp://alice:supersecret@mail.example.com:587 Basic YWxpY2U6c2VjcmV0 AKIAIOSFODNN7EXAMPLE SG.abcdefghijklmno.123 re_1234567890abcdef Credential=AKIA123/20270101/us-east-1/ses/aws4_request';
		$clean = \iikiti\CMS\Connectors\ConnectorErrorSanitizer::sanitize($raw);

		self::assertStringNotContainsString('supersecret', $clean);
		self::assertStringNotContainsString('YWxpY2U6c2VjcmV0', $clean);
		self::assertStringNotContainsString('AKIAIOSFODNN7EXAMPLE', $clean);
		self::assertStringNotContainsString('SG.abcdefghijklmno', $clean);
		self::assertStringNotContainsString('re_1234567890abcdef', $clean);
		self::assertStringNotContainsString('AKIA123', $clean);
	}
}
