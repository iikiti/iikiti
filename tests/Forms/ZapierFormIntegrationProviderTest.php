<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Forms;

use iikiti\CMS\Forms\Integration\FormIntegrationDispatchContext;
use iikiti\CMS\Webhook\PublicHttpUrlValidator;
use iikiti\Extension\FormsZapier\Integration\ZapierFormIntegrationProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ZapierFormIntegrationProviderTest extends TestCase
{
	public function testDispatchValidatesUrlAndPostsMappedPayload(): void
	{
		$capturedUrl = null;
		$capturedBody = null;
		$httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedUrl, &$capturedBody): MockResponse {
			$capturedUrl = $url;
			$capturedBody = $options['body'] ?? null;

			return new MockResponse('{"status":"success"}', ['http_code' => 200]);
		});

		$provider = new ZapierFormIntegrationProvider($httpClient, new PublicHttpUrlValidator());
		$result = $provider->dispatch(new FormIntegrationDispatchContext(
			siteId: 1,
			formId: 42,
			formSlug: 'contact',
			submissionId: 99,
			triggerEvent: 'submitted',
			payload: ['email' => 'alice@example.com'],
			config: ['hookUrl' => '  https://93.184.216.34/hooks/catch/12345/abcdef/  '],
			fieldMapping: ['email' => 'contact_email'],
		));

		self::assertTrue($result->success);
		self::assertSame(200, $result->statusCode);
		self::assertSame('https://93.184.216.34/hooks/catch/12345/abcdef/', $capturedUrl);
		self::assertIsString($capturedBody);
		self::assertStringContainsString('"contact_email":"alice@example.com"', $capturedBody);
	}

	public function testDispatchBlocksUnsafeHookUrl(): void
	{
		$called = false;
		$httpClient = new MockHttpClient(static function () use (&$called): MockResponse {
			$called = true;

			return new MockResponse('', ['http_code' => 200]);
		});

		$provider = new ZapierFormIntegrationProvider($httpClient, new PublicHttpUrlValidator());
		$result = $provider->dispatch(new FormIntegrationDispatchContext(
			siteId: 1,
			formId: 42,
			formSlug: 'contact',
			submissionId: 99,
			triggerEvent: 'submitted',
			payload: ['email' => 'alice@example.com'],
			config: ['hookUrl' => 'https://127.0.0.1/steal'],
			fieldMapping: [],
		));

		self::assertFalse($result->success);
		self::assertFalse($result->retryable);
		self::assertFalse($called);
		self::assertIsString($result->error);
		self::assertStringContainsString('Blocked Zapier URL:', $result->error);
	}
}
