<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Vision\HttpImageCaptioner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpImageCaptionerTest extends TestCase
{
	public function testOpenAiGeminiAndOllamaRequestsWithSafeHeadersRedirectsAndTruncation(): void
	{
		$requests = [];
		$longCaption = str_repeat('word ', 300);

		$mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, $longCaption): MockResponse {
			$requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

			return match (true) {
				str_contains($url, '/chat/completions') => new MockResponse(json_encode([
					'choices' => [['message' => ['content' => $longCaption]]],
				], JSON_THROW_ON_ERROR)),
				str_contains($url, ':generateContent') => new MockResponse(json_encode([
					'candidates' => [['content' => ['parts' => [['text' => '  Mountain   retreat camp  ']]]]],
				], JSON_THROW_ON_ERROR)),
				default => new MockResponse(json_encode([
					'response' => 'Ollama lakeside caption',
				], JSON_THROW_ON_ERROR)),
			};
		});

		$captioner = new HttpImageCaptioner($mock);

		$openAi = $captioner->caption('imgbytes', 'image/jpeg', new SemanticSearchConfig(
			provider: 'openai',
			endpoint: 'https://1.1.1.1/v1',
			apiKey: 'sk-open',
		));
		self::assertNotNull($openAi);
		self::assertSame(1000, mb_strlen($openAi, 'UTF-8'));
		self::assertSame(0, $requests[0]['options']['max_redirects']);

		$gemini = $captioner->caption('imgbytes', 'image/png', new SemanticSearchConfig(
			provider: 'gemini',
			endpoint: 'https://1.1.1.1',
			apiKey: 'gm-secret',
			visionModel: 'gemini-2.5-flash',
		));
		self::assertSame('Mountain retreat camp', $gemini);
		self::assertContains('x-goog-api-key: gm-secret', $requests[1]['options']['headers']);

		$_ENV[SemanticSearchConfig::ALLOW_PRIVATE_ENDPOINTS_ENV] = 'true';
		try {
			$ollama = $captioner->caption('imgbytes', 'image/jpeg', new SemanticSearchConfig(
				provider: 'ollama',
				endpoint: 'http://127.0.0.1:11434',
				apiKey: 'ollama-proxy-token',
				visionModel: 'llava',
			));
		} finally {
			unset($_ENV[SemanticSearchConfig::ALLOW_PRIVATE_ENDPOINTS_ENV]);
		}

		self::assertSame('Ollama lakeside caption', $ollama);
		self::assertContains('Authorization: Bearer ollama-proxy-token', $requests[2]['options']['headers']);
	}

	public function testThrowsOnHttpErrorResponse(): void
	{
		$mock = new MockHttpClient([new MockResponse('{}', ['http_code' => 502])]);
		$captioner = new HttpImageCaptioner($mock);

		$this->expectException(\RuntimeException::class);
		$captioner->caption('imgbytes', 'image/jpeg', new SemanticSearchConfig(
			provider: 'openai',
			endpoint: 'https://1.1.1.1/v1',
			apiKey: 'sk-open',
		));
	}
}
