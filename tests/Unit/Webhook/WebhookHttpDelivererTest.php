<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Webhook;

use iikiti\Extension\Webhooks\Service\WebhookHttpDeliverer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WebhookHttpDelivererTest extends TestCase
{
	public function testRejectsHttpSchemeWhenAllowHttpIsFalse(): void
	{
		$deliverer = new WebhookHttpDeliverer(new MockHttpClient(), allowPrivateNetwork: true, allowHttp: false);
		$result = $deliverer->send('http://hooks.example.com/cb', [], '{}', 5);

		self::assertFalse($result->isSuccess());
		self::assertFalse($result->isRetryable());
		self::assertTrue($result->ssrfBlocked);
		self::assertStringContainsString('https://', (string) $result->errorMessage);
	}

	public function testCapsResponseBodyAt4KiBAndParsesRetryAfterAndAllowedHeaders(): void
	{
		$largeBody = str_repeat('A', 10_000);
		$mock = new MockHttpClient(new MockResponse($largeBody, [
			'http_code' => 429,
			'response_headers' => [
				'content-type: text/plain',
				'retry-after: 120',
				'x-secret-internal: should-not-appear',
			],
		]));

		$deliverer = new WebhookHttpDeliverer($mock, allowPrivateNetwork: true, allowHttp: false);
		$result = $deliverer->send('https://hooks.example.com/cb', ['X-Test' => '1'], '{}', 5);

		self::assertSame(429, $result->httpStatus);
		self::assertTrue($result->isRetryable());
		self::assertSame(120, $result->retryAfterSeconds);
		self::assertSame(WebhookHttpDeliverer::MAX_RESPONSE_BODY_BYTES, strlen((string) $result->responseBodyExcerpt));
		self::assertSame(['content-type' => 'text/plain', 'retry-after' => '120'], $result->responseHeadersExcerpt);

		$deliverer->reset();
	}
}
