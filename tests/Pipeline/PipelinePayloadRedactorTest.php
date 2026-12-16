<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Pipeline;

use iikiti\CMS\Pipeline\Security\PipelinePayloadRedactor;
use PHPUnit\Framework\TestCase;

final class PipelinePayloadRedactorTest extends TestCase
{
	public function testMasksSensitiveKeysAndSockets(): void
	{
		$redactor = new PipelinePayloadRedactor();
		$redacted = $redactor->redact([
			'email' => 'user@example.com',
			'password' => 'super-secret',
			'nested' => [
				'api_key' => 'key-123',
				'safe' => 'ok',
			],
			'custom_socket' => 'hide-me',
		], ['custom_socket']);

		self::assertSame('user@example.com', $redacted['email']);
		self::assertSame('[REDACTED]', $redacted['password']);
		self::assertSame('[REDACTED]', $redacted['nested']['api_key']);
		self::assertSame('ok', $redacted['nested']['safe']);
		self::assertSame('[REDACTED]', $redacted['custom_socket']);
	}
}
