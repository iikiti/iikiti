<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderException;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderRegistry;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingPurpose;
use iikiti\Extension\SemanticSearch\Embedding\GeminiEmbeddingProvider;
use iikiti\Extension\SemanticSearch\Embedding\OllamaEmbeddingProvider;
use iikiti\Extension\SemanticSearch\Embedding\OpenAiCompatibleEmbeddingProvider;
use iikiti\Extension\SemanticSearch\Embedding\QueryEmbeddingCache;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class EmbeddingProvidersTest extends TestCase
{
	public function testOpenAiCompatibleProviderOrdersAndValidatesVectors(): void
	{
		$captured = [];
		$client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
			$captured = ['method' => $method, 'url' => $url, 'options' => $options];

			return new MockResponse(json_encode([
				'data' => [
					['index' => 1, 'embedding' => array_fill(0, 64, 0.25)],
					['index' => 0, 'embedding' => array_fill(0, 64, 0.5)],
				],
			], JSON_THROW_ON_ERROR));
		});

		$provider = new OpenAiCompatibleEmbeddingProvider($client);
		$config = new SemanticSearchConfig(
			provider: SemanticSearchConfig::PROVIDER_OPENAI,
			endpoint: 'https://api.openai.com/v1',
			model: 'text-embedding-3-small',
			dimensions: 64,
			apiKey: 'sk-test',
		);

		$vectors = $provider->embedTexts(['first', 'second'], $config, EmbeddingPurpose::Document);

		self::assertSame('POST', $captured['method']);
		self::assertSame('https://api.openai.com/v1/embeddings', $captured['url']);
		self::assertIsArray($captured['options'] ?? null);
		self::assertSame(0, $captured['options']['max_redirects']);
		self::assertCount(2, $vectors);
		self::assertSame(0.5, $vectors[0][0]);
		self::assertSame(0.25, $vectors[1][0]);
	}

	public function testGeminiProviderUsesHeaderNotQueryParamAndTaskType(): void
	{
		$captured = [];
		$client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
			$captured = ['method' => $method, 'url' => $url, 'options' => $options];

			return new MockResponse(json_encode([
				'embedding' => ['values' => array_fill(0, 64, 0.1)],
			], JSON_THROW_ON_ERROR));
		});

		$provider = new GeminiEmbeddingProvider($client);
		$config = new SemanticSearchConfig(
			provider: SemanticSearchConfig::PROVIDER_GEMINI,
			endpoint: 'https://generativelanguage.googleapis.com',
			model: 'gemini-embedding-001',
			dimensions: 64,
			apiKey: 'AIzaTestSecret',
		);

		$vectors = $provider->embedTexts(['refund policy'], $config, EmbeddingPurpose::Query);

		self::assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-embedding-001:embedContent', $captured['url']);
		self::assertStringNotContainsString('AIzaTestSecret', $captured['url']);
		self::assertIsArray($captured['options'] ?? null);
		self::assertContains('x-goog-api-key: AIzaTestSecret', $captured['options']['headers']);
		$body = json_decode((string) $captured['options']['body'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('RETRIEVAL_QUERY', $body['taskType']);
		self::assertSame(64, $body['outputDimensionality']);
		self::assertCount(1, $vectors);
	}

	public function testOllamaProviderRejectsZeroVectorsAndMarks429Retryable(): void
	{
		$zeroClient = new MockHttpClient([
			new MockResponse(json_encode(['embeddings' => [array_fill(0, 64, 0.0)]], JSON_THROW_ON_ERROR)),
		]);

		$prev = getenv(SemanticSearchConfig::ALLOW_PRIVATE_ENDPOINTS_ENV);
		putenv(SemanticSearchConfig::ALLOW_PRIVATE_ENDPOINTS_ENV.'=true');

		try {
			$ollama = new OllamaEmbeddingProvider($zeroClient);
			$config = new SemanticSearchConfig(
				provider: SemanticSearchConfig::PROVIDER_OLLAMA,
				dimensions: 64,
			);

			try {
				$ollama->embedTexts(['hello'], $config);
				self::fail('Expected zero-norm vector to be rejected.');
			} catch (EmbeddingProviderException $exception) {
				self::assertStringContainsString('zero-norm', $exception->getMessage());
			}

			$rateLimitedClient = new MockHttpClient([
				new MockResponse('{"error":"busy"}', ['http_code' => 429]),
			]);
			$ollamaRetry = new OllamaEmbeddingProvider($rateLimitedClient);
			try {
				$ollamaRetry->embedTexts(['hello'], $config);
				self::fail('Expected HTTP 429 exception.');
			} catch (EmbeddingProviderException $exception) {
				self::assertTrue($exception->retryable);
			}
		} finally {
			if (false === $prev) {
				putenv(SemanticSearchConfig::ALLOW_PRIVATE_ENDPOINTS_ENV);
			} else {
				putenv(SemanticSearchConfig::ALLOW_PRIVATE_ENDPOINTS_ENV.'='.$prev);
			}
		}
	}

	public function testQueryEmbeddingCacheDeduplicatesIdenticalQueries(): void
	{
		$calls = 0;
		$client = new MockHttpClient(static function () use (&$calls): MockResponse {
			++$calls;

			return new MockResponse(json_encode([
				'data' => [['index' => 0, 'embedding' => array_fill(0, 64, 0.4)]],
			], JSON_THROW_ON_ERROR));
		});

		$registry = new EmbeddingProviderRegistry([new OpenAiCompatibleEmbeddingProvider($client)]);
		$cache = new QueryEmbeddingCache($registry, new ArrayAdapter());
		$config = new SemanticSearchConfig(dimensions: 64, apiKey: 'sk-test');

		$first = $cache->getQueryEmbedding('  team   retreat ', $config);
		$second = $cache->getQueryEmbedding('team retreat', $config);

		self::assertSame(1, $calls);
		self::assertSame($first, $second);
	}
}
