<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use PHPUnit\Framework\TestCase;

final class AttributeSanitizerTest extends TestCase
{
	public function testDropsUnregisteredKeysAndRejectsPiiAndIps(): void
	{
		$sanitizer = new AttributeSanitizer();

		$result = $sanitizer->sanitizeAttributes(
			[
				'outcome' => 'handled',
				'unregistered' => 'secret',
				'ipv4' => '192.168.1.42',
				'ipv6' => '2001:db8::1',
				'email' => 'alice@example.com',
				'url' => 'https://example.com/a?token=1',
				'oversized' => str_repeat('a', 40),
				'count' => 5,
				'flag' => true,
			],
			['outcome', 'ipv4', 'ipv6', 'email', 'url', 'oversized', 'count', 'flag'],
		);

		self::assertSame([
			'outcome' => 'handled',
			'ipv4' => '_invalid',
			'ipv6' => '_invalid',
			'email' => '_invalid',
			'url' => '_invalid',
			'oversized' => '_invalid',
			'count' => 5,
			'flag' => true,
		], $result);
	}

	public function testSanitizesAnonymousContributorPayload(): void
	{
		$sanitizer = new AttributeSanitizer();

		$payload = $sanitizer->sanitizeContributorPayload([
			'deliveries_24h' => 120,
			'success_rate' => 0.99,
			'enabled' => true,
			'mode' => 'batch',
			'Bad-Key' => 1,
			'bad_nan' => \NAN,
			'nested' => ['a' => 1],
			'ip_leak' => '10.0.0.1',
			'url_leak' => 'https://site.local/secret',
		]);

		self::assertSame([
			'deliveries_24h' => 120,
			'success_rate' => 0.99,
			'enabled' => true,
			'mode' => 'batch',
			'ip_leak' => '_invalid',
			'url_leak' => '_invalid',
		], $payload);
	}
}
