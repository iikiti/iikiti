<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\AiAuthoring;

use iikiti\Extension\AiAuthoring\Provider\AnthropicLayoutProvider;
use iikiti\Extension\AiAuthoring\Provider\GeminiLayoutProvider;
use iikiti\Extension\AiAuthoring\Provider\OllamaLayoutProvider;
use iikiti\Extension\AiAuthoring\Provider\OpenAiLayoutProvider;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AiJsonCompletionProvidersTest extends TestCase
{
	/** @var array<string, mixed> */
	private const array SCHEMA = [
		'type' => 'object',
		'properties' => ['suggestions' => ['type' => 'array']],
		'required' => ['suggestions'],
	];

	public function testOpenAiSendsJsonSchemaAndDecodesContent(): void
	{
		$capturedBody = null;
		$client = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody): MockResponse {
			$capturedBody = json_decode((string) $options['body'], true);

			return new MockResponse(json_encode([
				'choices' => [['message' => ['content' => '{"suggestions":[{"label":"1","reason":"Fits"}]}']]],
				'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20, 'total_tokens' => 30],
			], JSON_THROW_ON_ERROR));
		});

		$config = new AiAuthoringConfig(provider: AiAuthoringConfig::PROVIDER_OPENAI, apiKey: 'sk-test', endpoint: 'https://1.1.1.1');
		$response = new OpenAiLayoutProvider($client)->completeJson('sys', 'user', self::SCHEMA, $config);

		self::assertSame('json_schema', $capturedBody['response_format']['type']);
		self::assertSame(self::SCHEMA, $capturedBody['response_format']['json_schema']['schema']);
		self::assertSame('1', $response->decoded['suggestions'][0]['label']);
		self::assertSame(30, $response->usage['total_tokens']);
	}

	public function testAnthropicPrefersToolUseInput(): void
	{
		$client = new MockHttpClient(new MockResponse(json_encode([
			'content' => [['type' => 'tool_use', 'name' => 'emit_json_result', 'input' => ['suggestions' => [['label' => '2', 'reason' => 'Matches']]]]],
			'usage' => ['input_tokens' => 5, 'output_tokens' => 8],
		], JSON_THROW_ON_ERROR)));

		$config = new AiAuthoringConfig(provider: AiAuthoringConfig::PROVIDER_ANTHROPIC, apiKey: 'sk-ant', endpoint: 'https://1.1.1.1');
		$response = new AnthropicLayoutProvider($client)->completeJson('sys', 'user', self::SCHEMA, $config);

		self::assertSame('2', $response->decoded['suggestions'][0]['label']);
		self::assertSame(5, $response->usage['prompt_tokens']);
	}

	public function testGeminiSendsResponseSchema(): void
	{
		$capturedBody = null;
		$client = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody): MockResponse {
			$capturedBody = json_decode((string) $options['body'], true);

			return new MockResponse(json_encode([
				'candidates' => [['content' => ['parts' => [['text' => '{"suggestions":[]}']]]]],
				'usageMetadata' => ['promptTokenCount' => 3, 'candidatesTokenCount' => 4, 'totalTokenCount' => 7],
			], JSON_THROW_ON_ERROR));
		});

		$config = new AiAuthoringConfig(provider: AiAuthoringConfig::PROVIDER_GEMINI, apiKey: 'gem-key', endpoint: 'https://1.1.1.1');
		$response = new GeminiLayoutProvider($client)->completeJson('sys', 'user', self::SCHEMA, $config);

		self::assertSame(self::SCHEMA, $capturedBody['generationConfig']['responseSchema']);
		self::assertSame([], $response->decoded['suggestions']);
		self::assertSame(7, $response->usage['total_tokens']);
	}

	public function testOllamaSendsJsonSchemaInFormat(): void
	{
		$capturedBody = null;
		$client = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody): MockResponse {
			$capturedBody = json_decode((string) $options['body'], true);

			return new MockResponse(json_encode([
				'message' => ['content' => '{"suggestions":[]}'],
				'prompt_eval_count' => 11,
				'eval_count' => 6,
			], JSON_THROW_ON_ERROR));
		});

		$config = new AiAuthoringConfig(provider: AiAuthoringConfig::PROVIDER_OLLAMA, endpoint: 'https://1.1.1.1');
		$response = new OllamaLayoutProvider($client)->completeJson('sys', 'user', self::SCHEMA, $config);

		self::assertSame(self::SCHEMA, $capturedBody['format']);
		self::assertSame([], $response->decoded['suggestions']);
		self::assertSame(11, $response->usage['prompt_tokens']);
	}
}
