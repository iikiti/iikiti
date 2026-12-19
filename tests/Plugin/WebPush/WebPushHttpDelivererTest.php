<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\WebPush;

use iikiti\Extension\WebPush\Service\WebPushHttpDeliverer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WebPushHttpDelivererTest extends TestCase
{
	public function testClassifies201Gone429And401Responses(): void
	{
		$mock = new MockHttpClient(static function (string $method, string $url): MockResponse {
			return match (true) {
				str_contains($url, '/ok') => new MockResponse('', ['http_code' => 201]),
				str_contains($url, '/gone') => new MockResponse('', ['http_code' => 410]),
				str_contains($url, '/limit') => new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After: 45']]),
				str_contains($url, '/unauth') => new MockResponse('', ['http_code' => 401]),
				default => new MockResponse('err', ['http_code' => 500]),
			};
		});

		$deliverer = new WebPushHttpDeliverer($mock, environment: 'test', allowPrivateNetwork: true);
		$base = ['authorization' => 'vapid t=x, k=y', 'body' => 'bin', 'ttl' => 60, 'urgency' => 'normal'];

		$results = $deliverer->sendBatch([
			1 => ['endpoint' => 'https://push.example.com/ok', ...$base],
			2 => ['endpoint' => 'https://push.example.com/gone', ...$base],
			3 => ['endpoint' => 'https://push.example.com/limit', ...$base],
			4 => ['endpoint' => 'https://push.example.com/unauth', ...$base],
		]);

		self::assertSame('sent', $results[1]->outcome);
		self::assertSame(201, $results[1]->httpStatus);
		self::assertSame('gone', $results[2]->outcome);
		self::assertSame(410, $results[2]->httpStatus);
		self::assertSame('retrying', $results[3]->outcome);
		self::assertSame(429, $results[3]->httpStatus);
		self::assertSame(45, $results[3]->retryAfterSeconds);
		self::assertSame('failed', $results[4]->outcome);
		self::assertSame(401, $results[4]->httpStatus);
	}

	public function testBlocksHttpSchemeInProd(): void
	{
		$mock = new MockHttpClient();
		$deliverer = new WebPushHttpDeliverer($mock, environment: 'prod');

		self::assertFalse($deliverer->isAllowedEndpoint('http://push.example.com/send'));
		self::assertTrue($deliverer->isAllowedEndpoint('https://push.example.com/send'));

		$results = $deliverer->sendBatch([
			1 => [
				'endpoint' => 'http://push.example.com/send',
				'authorization' => 'vapid t=x, k=y',
				'body' => 'bin',
				'ttl' => 60,
				'urgency' => 'normal',
			],
		]);

		self::assertTrue($results[1]->ssrfBlocked);
		self::assertSame('failed', $results[1]->outcome);
	}
}
