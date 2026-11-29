<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use PHPUnit\Framework\TestCase;

final class SemanticSearchConfigTest extends TestCase
{
	public function testDefaultsAndSanitizedRedaction(): void
	{
		$config = new SemanticSearchConfig(apiKey: 'sk-super-secret', apiKeySource: 'secret');
		$sanitized = $config->toSanitizedArray();

		self::assertSame(SemanticSearchConfig::PROVIDER_OPENAI, $sanitized['provider']);
		self::assertSame('https://api.openai.com/v1', $sanitized['resolvedEndpoint']);
		self::assertSame('text-embedding-3-small', $sanitized['model']);
		self::assertSame(1536, $sanitized['dimensions']);
		self::assertTrue($sanitized['hasApiKey']);
		self::assertSame('secret', $sanitized['apiKeySource']);
		self::assertSame('********', $sanitized['apiKeyMasked']);
		self::assertArrayNotHasKey('apiKey', $sanitized);
		self::assertFalse($sanitized['visionCaptioningEnabled']);
		self::assertFalse($sanitized['captionPrivateAssets']);
		self::assertFalse($sanitized['embedPrivateAssets']);
	}

	public function testOllamaDefaultDoesNotThrowAndEnvKeyFallbackIsScopedToMatchingProviderAndEndpoint(): void
	{
		$app = new Application();
		$app->setConfiguration(new Configuration([
			'plugins' => [
				'configuration' => [
					SemanticSearchConfig::PLUGIN_SLUG => [
						'provider' => 'ollama',
					],
				],
			],
		]));

		// Provider was overridden from env default ("openai") to "ollama": env key must NOT attach.
		$overriddenConfig = SemanticSearchConfig::fromApplicationAndEnv($app, null, ['apiKey' => 'sk-env-key']);
		self::assertSame('ollama', $overriddenConfig->provider);
		self::assertSame('http://127.0.0.1:11434', $overriddenConfig->resolvedEndpoint());
		self::assertSame('none', $overriddenConfig->apiKeySource);
		self::assertSame('', $overriddenConfig->apiKey);
		self::assertFalse($overriddenConfig->requiresApiKey());
		self::assertTrue($overriddenConfig->isConfigured());

		// Matching env provider + endpoint attaches the env key.
		$matchingApp = new Application();
		$matchingApp->setConfiguration(new Configuration([]));
		$matchingConfig = SemanticSearchConfig::fromApplicationAndEnv($matchingApp, null, ['provider' => 'openai', 'apiKey' => 'sk-env-key']);
		self::assertSame('env', $matchingConfig->apiKeySource);
		self::assertSame('sk-env-key', $matchingConfig->apiKey);

		// Stored custom endpoint diverging from env endpoint must NOT receive env key.
		$customEndpointApp = new Application();
		$customEndpointApp->setConfiguration(new Configuration([
			'plugins' => [
				'configuration' => [
					SemanticSearchConfig::PLUGIN_SLUG => [
						'provider' => 'openai',
						'endpoint' => 'https://attacker.example/v1',
					],
				],
			],
		]));
		$blockedEnvConfig = SemanticSearchConfig::fromApplicationAndEnv($customEndpointApp, null, ['provider' => 'openai', 'apiKey' => 'sk-env-key']);
		self::assertSame('none', $blockedEnvConfig->apiKeySource);
		self::assertSame('', $blockedEnvConfig->apiKey);
	}

	public function testSsrfBlocksHttpPublicEndpointsQueriesFragmentsTrailingDotsAndSpecialIpv6Ranges(): void
	{
		$blocked = [
			'http://api.openai.com/v1',
			'https://api.openai.com./v1',
			'https://api.openai.com/v1?foo=bar',
			'https://api.openai.com/v1#frag',
			'http://127.0.0.1:11434',
			'http://localhost:11434',
			'https://ollama.internal/api',
			'http://10.0.0.5:8000',
			'http://169.254.169.254/latest/meta-data',
			'http://100.64.0.1:8080',
			'https://[::ffff:127.0.0.1]:11434',
			'https://[64:ff9b::127.0.0.1]/v1',
			'https://[2002:7f00:1::1]/v1',
			'https://[100::1]/v1',
			'https://user:pass@api.openai.com/v1',
			'ftp://api.openai.com/v1',
		];

		foreach ($blocked as $url) {
			try {
				SemanticSearchConfig::assertSafeEndpointUrl($url, 'endpoint', false, false);
				self::fail(sprintf('Expected SSRF validation to reject "%s".', $url));
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}

		self::assertSame(
			'http://127.0.0.1:11434',
			SemanticSearchConfig::assertSafeEndpointUrl('http://127.0.0.1:11434/', 'endpoint', true, false),
		);
		self::assertSame(
			'https://api.openai.com/v1',
			SemanticSearchConfig::assertSafeEndpointUrl('https://api.openai.com/v1/', 'endpoint', false, false),
		);
	}

	public function testValidateModelIdentifierRejectsTraversalAndQueryTokens(): void
	{
		self::assertSame('models/gemini-embedding-001', SemanticSearchConfig::validateModelIdentifier('models/gemini-embedding-001'));

		foreach (['../secret', '/leading-slash', 'gpt?foo=bar', 'gpt#frag', ''] as $invalid) {
			try {
				SemanticSearchConfig::validateModelIdentifier($invalid);
				self::fail(sprintf('Expected invalid model "%s" to be rejected.', $invalid));
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
