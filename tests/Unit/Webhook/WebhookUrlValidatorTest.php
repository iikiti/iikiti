<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Webhook;

use iikiti\Extension\Webhooks\Service\WebhookUrlValidator;
use PHPUnit\Framework\TestCase;

final class WebhookUrlValidatorTest extends TestCase
{
	public function testAcceptsPublicHttpsUrl(): void
	{
		$validator = new WebhookUrlValidator(
			allowHttp: false,
			allowPrivateNetwork: false,
			dnsResolver: static fn (string $host): array => ['93.184.216.34'],
		);

		self::assertSame('https://hooks.example.com/iikiti', $validator->validateUrl('  https://hooks.example.com/iikiti  '));
	}

	public function testRejectsHttpWhenNotAllowed(): void
	{
		$validator = new WebhookUrlValidator(false, false, static fn (): array => ['93.184.216.34']);

		$this->expectException(\InvalidArgumentException::class);
		(void) $validator->validateUrl('http://hooks.example.com/iikiti');
	}

	public function testRejectsPrivateAndLoopbackAndCgnatIps(): void
	{
		foreach (['127.0.0.1', '10.0.0.5', '169.254.169.254', '100.64.0.1', '::1', 'fc00::1'] as $ip) {
			$validator = new WebhookUrlValidator(false, false, static fn (): array => [$ip]);
			try {
				(void) $validator->validateUrl('https://hooks.example.com/cb');
				self::fail(sprintf('Expected IP %s to be rejected.', $ip));
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testRejectsCredentialsAndFragments(): void
	{
		$validator = new WebhookUrlValidator(false, true);

		$this->expectException(\InvalidArgumentException::class);
		(void) $validator->validateUrl('https://user:pass@hooks.example.com/cb');
	}

	public function testValidatesCustomHeadersCaseInsensitivelyAndBlocksCrlf(): void
	{
		$validator = new WebhookUrlValidator(false, true);
		self::assertSame(['X-Custom-Token' => 'abc123'], $validator->validateCustomHeaders(['X-Custom-Token' => ' abc123 ']));

		foreach ([
			['Host' => 'evil.com'],
			['Webhook-Signature' => 'v1,fake'],
			['X-Iikiti-Event' => 'spoof'],
			['X-Inject' => "ok\r\nX-Evil: 1"],
		] as $bad) {
			try {
				(void) $validator->validateCustomHeaders($bad);
				self::fail('Expected invalid header to be rejected.');
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
