<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ContentHealth;

use iikiti\Extension\ContentHealth\Service\ExternalLinkChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ExternalLinkCheckerTest extends TestCase
{
	public function testBlocksSsrfPrivateCgnatLoopbackAndNonStandardPorts(): void
	{
		$client = new MockHttpClient();
		$checker = new ExternalLinkChecker($client, static fn (string $host): array => ['127.0.0.1']);

		self::assertSame('ssrf_blocked', $checker->checkUrl('https://localhost/test')->failureReason);
		self::assertSame('ssrf_blocked', $checker->checkUrl('https://127.0.0.1/test')->failureReason);
		self::assertSame('ssrf_blocked', $checker->checkUrl('https://10.0.0.1/test')->failureReason);
		self::assertSame('ssrf_blocked', $checker->checkUrl('https://100.64.0.1/test')->failureReason);
		self::assertSame('ssrf_blocked', $checker->checkUrl('https://internal.example.com/test')->failureReason);
		self::assertSame('blocked_port', $checker->checkUrl('https://example.com:8443/test')->failureReason);
		self::assertSame('ssrf_blocked', $checker->checkUrl('https://example.com./test')->failureReason);
		self::assertFalse($checker->isPublicIp('::ffff:127.0.0.1'));
		self::assertFalse($checker->isPublicIp('::ffff:7f00:1'));
		self::assertFalse($checker->isPublicIp('::ffff:a9fe:a9fe'));
		self::assertFalse($checker->isPublicIp('64:ff9b::10.0.0.1'));
		self::assertTrue($checker->isPublicIp('93.184.216.34'));
	}

	public function testFallsBackFromHead405ToGetAndBlocksRedirectToPrivateIp(): void
	{
		$client = new MockHttpClient([
			new MockResponse('', ['http_code' => 405]),
			new MockResponse('ok', ['http_code' => 200]),
			new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'http://169.254.169.254/latest/meta-data/']]),
		]);
		$checker = new ExternalLinkChecker($client, static fn (string $host): array => ['93.184.216.34']);

		$ok = $checker->checkUrl('https://example.com/page');
		self::assertTrue($ok->ok);
		self::assertSame(200, $ok->httpStatus);

		$blocked = $checker->checkUrl('https://example.com/redirect-ssrf');
		self::assertFalse($blocked->ok);
		self::assertSame('ssrf_blocked', $blocked->failureReason);
	}

	public function testResolvesRelativeRedirectsCleanly(): void
	{
		$client = new MockHttpClient([
			new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => '/moved-here']]),
			new MockResponse('', ['http_code' => 200]),
		]);
		$checker = new ExternalLinkChecker($client, static fn (string $host): array => ['93.184.216.34']);

		$ok = $checker->checkUrl('https://example.com/old');
		self::assertTrue($ok->ok);
		self::assertSame(200, $ok->httpStatus);
	}
}
