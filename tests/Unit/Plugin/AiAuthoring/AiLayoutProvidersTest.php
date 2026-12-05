<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\AiAuthoring;

use iikiti\Extension\AiAuthoring\Provider\AnthropicLayoutProvider;
use iikiti\Extension\AiAuthoring\Provider\GeminiLayoutProvider;
use iikiti\Extension\AiAuthoring\Provider\LayoutPrompt;
use iikiti\Extension\AiAuthoring\Provider\OllamaLayoutProvider;
use iikiti\Extension\AiAuthoring\Provider\OpenAiLayoutProvider;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AiLayoutProvidersTest extends TestCase
{
	public function testAnthropicExtractsForcedToolUseInput(): void
	{
		$capturedBody = null;
		$capturedHeaders = [];
		$client = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody, &$capturedHeaders): MockResponse {
			$capturedBody = json_decode((string) ($options['body'] ?? ''), true);
			$capturedHeaders = $options['normalized_headers'] ?? [];

			return new MockResponse(json_encode([
				'content' => [[
					'type' => 'tool_use',
					'id' => 'toolu_1',
					'name' => 'emit_block_layout',
					'input' => [
						'nodes' => [['type' => 'container', 'children' => []]],
						'summary' => 'Added empty section',
					],
				]],
				'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
			], JSON_THROW_ON_ERROR));
		});

		$provider = new AnthropicLayoutProvider($client);
		$config = new AiAuthoringConfig(enabled: true, provider: 'anthropic', endpoint: 'https://1.1.1.1', apiKey: 'sk-ant-test');
		$response = $provider->generateLayoutJson(new LayoutPrompt('sys', 'user'), $config);

		self::assertSame(['type' => 'tool', 'name' => 'emit_block_layout'], $capturedBody['tool_choice'] ?? null);
		self::assertArrayHasKey('x-api-key', $capturedHeaders);
		self::assertSame('Added empty section', $response->decoded['summary']);
		self::assertCount(1, $response->decoded['nodes']);
	}

	public function testAnthropicFallsBackToFencedTextJson(): void
	{
		$client = new MockHttpClient(new MockResponse(json_encode([
			'content' => [[
				'type' => 'text',
				'text' => "```json\n{\"nodes\":[{\"type\":\"container\",\"children\":[]}],\"summary\":\"Fenced\"}\n```",
			]],
		], JSON_THROW_ON_ERROR)));

		$provider = new AnthropicLayoutProvider($client);
		$config = new AiAuthoringConfig(enabled: true, provider: 'anthropic', endpoint: 'https://1.1.1.1', apiKey: 'sk-ant-test');
		$response = $provider->generateLayoutJson(new LayoutPrompt('sys', 'user'), $config);

		self::assertSame('Fenced', $response->decoded['summary']);
	}

	public function testGeminiSendsApiKeyInHeaderNotQueryString(): void
	{
		$capturedUrl = '';
		$capturedHeaders = [];
		$client = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedUrl, &$capturedHeaders): MockResponse {
			$capturedUrl = $url;
			$capturedHeaders = $options['normalized_headers'] ?? [];

			return new MockResponse(json_encode([
				'candidates' => [[
					'content' => ['parts' => [['text' => '{"nodes":[{"type":"container","children":[]}],"summary":"Gemini"}']]],
				]],
			], JSON_THROW_ON_ERROR));
		});

		$provider = new GeminiLayoutProvider($client);
		$config = new AiAuthoringConfig(enabled: true, provider: 'gemini', endpoint: 'https://1.1.1.1', apiKey: 'gem-secret');
		$response = $provider->generateLayoutJson(new LayoutPrompt('sys', 'user'), $config);

		self::assertStringNotContainsString('gem-secret', $capturedUrl);
		self::assertArrayHasKey('x-goog-api-key', $capturedHeaders);
		self::assertSame('Gemini', $response->decoded['summary']);
	}

	public function testOpenAiAndOllamaParseJsonResponses(): void
	{
		$openAiClient = new MockHttpClient(new MockResponse(json_encode([
			'choices' => [['message' => ['content' => '{"nodes":[{"type":"container","children":[]}],"summary":"OpenAI"}']]],
		], JSON_THROW_ON_ERROR)));
		$openAi = new OpenAiLayoutProvider($openAiClient);
		$openAiRes = $openAi->generateLayoutJson(
			new LayoutPrompt('sys', 'user'),
			new AiAuthoringConfig(enabled: true, provider: 'openai', endpoint: 'https://1.1.1.1', apiKey: 'sk-test'),
		);
		self::assertSame('OpenAI', $openAiRes->decoded['summary']);

		$ollamaClient = new MockHttpClient(new MockResponse(json_encode([
			'message' => ['content' => '{"nodes":[{"type":"container","children":[]}],"summary":"Ollama"}'],
		], JSON_THROW_ON_ERROR)));
		$ollama = new OllamaLayoutProvider($ollamaClient);
		$ollamaRes = $ollama->generateLayoutJson(
			new LayoutPrompt('sys', 'user'),
			new AiAuthoringConfig(enabled: true, provider: 'ollama', endpoint: 'http://127.0.0.1:11434'),
		);
		self::assertSame('Ollama', $ollamaRes->decoded['summary']);
	}
}
