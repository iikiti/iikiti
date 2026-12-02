<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\DamEnrichment;

use iikiti\Extension\DamEnrichment\Provider\EnrichmentInput;
use iikiti\Extension\DamEnrichment\Provider\GeminiEnrichmentProvider;
use iikiti\Extension\DamEnrichment\Provider\OllamaEnrichmentProvider;
use iikiti\Extension\DamEnrichment\Provider\OpenAiEnrichmentProvider;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use iikiti\Extension\DamEnrichment\Service\EnrichmentResultSanitizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class EnrichmentProvidersTest extends TestCase
{
	protected function tearDown(): void
	{
		unset($_ENV[DamEnrichmentConfig::ALLOW_PRIVATE_ENDPOINTS_ENV], $_SERVER[DamEnrichmentConfig::ALLOW_PRIVATE_ENDPOINTS_ENV]);
		putenv(DamEnrichmentConfig::ALLOW_PRIVATE_ENDPOINTS_ENV);
	}

	public function testOpenAiProviderParsesJsonAndStripsFences(): void
	{
		$_ENV[DamEnrichmentConfig::ALLOW_PRIVATE_ENDPOINTS_ENV] = 'true';

		$client = new MockHttpClient([
			new MockResponse(json_encode([
				'choices' => [[
					'message' => [
						'content' => "```json\n{\"alt\":{\"en\":\"Red barn in snowy field\"},\"decorative\":false,\"description\":{\"en\":\"A red wooden barn stands in a snow-covered pasture.\"},\"tags\":[\"barn\",\"winter\"]}\n```",
					],
				]],
			], JSON_THROW_ON_ERROR)),
		]);

		$provider = new OpenAiEnrichmentProvider($client, new EnrichmentResultSanitizer());
		$config = new DamEnrichmentConfig(
			enabled: true,
			provider: DamEnrichmentConfig::PROVIDER_OPENAI,
			endpoint: 'http://127.0.0.1:8080/v1',
			apiKey: 'test-key',
		);

		$output = $provider->enrich(
			new EnrichmentInput('barn.jpg', 'image/jpeg', ['en'], 5, 'img-bytes', 'image/jpeg'),
			$config,
		);

		self::assertSame(['en' => 'Red barn in snowy field'], $output->alt);
		self::assertSame(['en' => 'A red wooden barn stands in a snow-covered pasture.'], $output->description);
		self::assertSame(['barn', 'winter'], $output->tags);
		self::assertFalse($output->decorative);
	}

	public function testGeminiProviderExtractsOcrAndTestsConnection(): void
	{
		$_ENV[DamEnrichmentConfig::ALLOW_PRIVATE_ENDPOINTS_ENV] = 'true';

		$client = new MockHttpClient([
			new MockResponse(json_encode([
				'candidates' => [[
					'content' => [
						'parts' => [['text' => 'Invoice #42']],
					],
				]],
			], JSON_THROW_ON_ERROR)),
			new MockResponse(json_encode(['candidates' => [['content' => ['parts' => [['text' => 'OK']]]]]], JSON_THROW_ON_ERROR)),
		]);

		$provider = new GeminiEnrichmentProvider($client, new EnrichmentResultSanitizer());
		$config = new DamEnrichmentConfig(
			enabled: true,
			provider: DamEnrichmentConfig::PROVIDER_GEMINI,
			endpoint: 'http://127.0.0.1:8081',
			apiKey: 'gem-key',
		);

		$ocr = $provider->extractOcrText('png-bytes', 'image/png', $config);
		self::assertSame('Invoice #42', $ocr);

		$provider->testConnection($config);
		self::assertSame(2, $client->getRequestsCount());
	}

	public function testOllamaProviderParsesEnrichment(): void
	{
		$_ENV[DamEnrichmentConfig::ALLOW_PRIVATE_ENDPOINTS_ENV] = 'true';

		$client = new MockHttpClient([
			new MockResponse(json_encode([
				'response' => json_encode([
					'alt' => ['en' => 'Team meeting around table'],
					'decorative' => false,
					'description' => ['en' => 'Four colleagues discussing a chart.'],
					'tags' => ['meeting', 'office'],
				], JSON_THROW_ON_ERROR),
			], JSON_THROW_ON_ERROR)),
		]);

		$provider = new OllamaEnrichmentProvider($client, new EnrichmentResultSanitizer());
		$config = new DamEnrichmentConfig(
			enabled: true,
			provider: DamEnrichmentConfig::PROVIDER_OLLAMA,
			endpoint: 'http://127.0.0.1:11434',
		);

		$output = $provider->enrich(
			new EnrichmentInput('team.png', 'image/png', ['en'], 5, 'img', 'image/png'),
			$config,
		);

		self::assertSame(['en' => 'Team meeting around table'], $output->alt);
		self::assertSame(['meeting', 'office'], $output->tags);
	}
}
