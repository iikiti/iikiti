<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Webhook;

use iikiti\CMS\Webhook\PublicHttpUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicHttpUrlValidatorTest extends TestCase
{
	private PublicHttpUrlValidator $validator;

	protected function setUp(): void
	{
		$this->validator = new PublicHttpUrlValidator();
	}

	public function testAcceptsPublicHttpsUrl(): void
	{
		$url = 'https://hooks.zapier.com/hooks/catch/12345/abcdef/';
		self::assertSame($url, $this->validator->assertValid('  '.$url.'  '));
	}

	#[DataProvider('provideInvalidUrls')]
	public function testRejectsUnsafeOrInvalidUrls(string $url): void
	{
		$this->expectException(\InvalidArgumentException::class);
		(void) $this->validator->assertValid($url);
	}

	/** @return iterable<string,array{0:string}> */
	public static function provideInvalidUrls(): iterable
	{
		yield 'empty' => [''];
		yield 'http scheme' => ['http://hooks.zapier.com/hooks/catch/1/2/'];
		yield 'embedded credentials' => ['https://user:pass@hooks.zapier.com/hooks/catch/1/2/'];
		yield 'non-standard port' => ['https://hooks.zapier.com:8443/hooks/catch/1/2/'];
		yield 'localhost' => ['https://localhost/hook'];
		yield 'dot local' => ['https://service.local/hook'];
		yield 'dot internal' => ['https://metadata.internal/hook'];
		yield 'loopback ipv4' => ['https://127.0.0.1/hook'];
		yield 'private ipv4' => ['https://10.0.0.1/hook'];
		yield 'cgnat ipv4' => ['https://100.64.0.1/hook'];
		yield 'metadata ipv4' => ['https://169.254.169.254/latest/meta-data/'];
		yield 'loopback ipv6' => ['https://[::1]/hook'];
		yield 'ipv4-mapped ipv6' => ['https://[::ffff:127.0.0.1]/hook'];
		yield 'ipv4-mapped ipv6 hex' => ['https://[::ffff:7f00:1]/hook'];
		yield 'non-dotted hex ipv4' => ['https://0x7f000001/hook'];
		yield 'non-dotted dec ipv4' => ['https://2130706433/hook'];
		yield 'trailing dot localhost' => ['https://localhost./hook'];
		yield 'fragment' => ['https://93.184.216.34/hook#frag'];
	}
}
