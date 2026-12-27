<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Transfer\Config;

use iikiti\CMS\Transfer\Config\SecretSanitizer;
use PHPUnit\Framework\TestCase;

final class ConfigCodecSecretComplianceTest extends TestCase
{
	public function testSanitizePropertiesReplacesSensitiveValuesWithPlaceholders(): void
	{
		$result = SecretSanitizer::sanitizeProperties([
			'title' => 'Safe Title',
			'api_key' => 'super-secret-token',
			'webhook_secret' => 'whsec_12345',
		]);

		self::assertSame('Safe Title', $result['sanitized']['title']);
		self::assertSame(['secretRef' => 'api_key'], $result['sanitized']['api_key']);
		self::assertSame(['secretRef' => 'webhook_secret'], $result['sanitized']['webhook_secret']);
		self::assertSame(['api_key', 'webhook_secret'], $result['secretRefs']);

		SecretSanitizer::assertNoRawSecrets($result['sanitized']);
	}

	public function testAssertNoRawSecretsFailsClosedOnRawCredential(): void
	{
		$this->expectException(\LogicException::class);
		$this->expectExceptionMessage('Secret or credential value detected');
		SecretSanitizer::assertNoRawSecrets([
			'nested' => ['client_secret' => 'raw-value'],
		]);
	}

	public function testSanitizePropertiesIsRecursive(): void
	{
		$result = SecretSanitizer::sanitizeProperties([
			'outer' => [
				'safe' => 'ok',
				'client_secret' => 'must-be-scrubbed',
			],
		]);

		self::assertSame(['safe' => 'ok', 'client_secret' => ['secretRef' => 'client_secret']], $result['sanitized']['outer']);
		self::assertSame(['outer.client_secret'], $result['secretRefs']);
		SecretSanitizer::assertNoRawSecrets($result['sanitized']);
	}
}
