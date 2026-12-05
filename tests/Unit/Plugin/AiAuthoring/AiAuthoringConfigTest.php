<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\AiAuthoring;

use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use PHPUnit\Framework\TestCase;

final class AiAuthoringConfigTest extends TestCase
{
	public function testSupportsAllFourProvidersWithDefaults(): void
	{
		foreach (AiAuthoringConfig::ALLOWED_PROVIDERS as $provider) {
			$config = new AiAuthoringConfig(enabled: true, provider: $provider);
			self::assertSame($provider, $config->provider);
			self::assertSame(AiAuthoringConfig::DEFAULT_ENDPOINTS[$provider], $config->resolvedEndpoint());
			self::assertSame(AiAuthoringConfig::DEFAULT_MODELS[$provider], $config->model);
		}
	}

	public function testRejectsPrivateAndMetadataEndpointsByDefault(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		AiAuthoringConfig::validateAndResolveEndpointUrl('https://169.254.169.254/latest/meta-data', 'endpoint', resolveDns: false);
	}

	public function testRejectsHttpLoopbackForCloudProvidersButAllowsForOllama(): void
	{
		$ollama = AiAuthoringConfig::validateAndResolveEndpointUrl(
			'http://127.0.0.1:11434',
			'endpoint',
			resolveDns: false,
			allowLoopbackHttp: true,
		);
		self::assertSame('127.0.0.1', $ollama['host']);
		self::assertNull($ollama['resolvedIp']);

		$this->expectException(\InvalidArgumentException::class);
		AiAuthoringConfig::validateAndResolveEndpointUrl(
			'http://127.0.0.1:11434',
			'endpoint',
			resolveDns: false,
			allowLoopbackHttp: false,
		);
	}

	public function testRejectsRfc1918EvenForOllamaWithoutPrivateEnvFlag(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		AiAuthoringConfig::validateAndResolveEndpointUrl(
			'http://10.0.0.5:11434',
			'endpoint',
			resolveDns: false,
			allowLoopbackHttp: true,
		);
	}

	public function testRedactedArrayNeverIncludesPlaintextApiKey(): void
	{
		$config = new AiAuthoringConfig(enabled: true, provider: 'anthropic', apiKey: 'sk-ant-secret-123', apiKeySource: 'secret');
		$redacted = $config->toRedactedArray();

		self::assertTrue($redacted['apiKeyConfigured']);
		self::assertSame('secret', $redacted['apiKeySource']);
		self::assertArrayNotHasKey('apiKey', $redacted);
		self::assertStringNotContainsString('sk-ant-secret-123', json_encode($redacted, JSON_THROW_ON_ERROR));
	}
}
