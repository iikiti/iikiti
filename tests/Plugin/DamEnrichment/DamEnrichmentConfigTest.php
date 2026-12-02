<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\DamEnrichment;

use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use PHPUnit\Framework\TestCase;

final class DamEnrichmentConfigTest extends TestCase
{
	protected function tearDown(): void
	{
		unset($_ENV[DamEnrichmentConfig::ALLOW_PRIVATE_ENDPOINTS_ENV], $_SERVER[DamEnrichmentConfig::ALLOW_PRIVATE_ENDPOINTS_ENV]);
		putenv(DamEnrichmentConfig::ALLOW_PRIVATE_ENDPOINTS_ENV);
	}

	public function testDefaultsAndPublicArrayNeverLeakApiKey(): void
	{
		$config = new DamEnrichmentConfig(
			enabled: true,
			provider: DamEnrichmentConfig::PROVIDER_OPENAI,
			apiKey: 'sk-super-secret-value',
			apiKeySource: 'secret',
		);

		self::assertTrue($config->enabled);
		self::assertSame('openai', $config->provider);
		self::assertSame('gpt-4o-mini', $config->model);
		self::assertSame('https://api.openai.com/v1', $config->resolvedEndpoint());
		self::assertTrue($config->isConfigured());
		self::assertTrue($config->isEndpointAllowed());

		$public = $config->toPublicArray();
		self::assertArrayNotHasKey('apiKey', $public);
		self::assertTrue($public['hasApiKey']);
		self::assertSame('secret', $public['apiKeySource']);
	}

	public function testRejectsHttpLoopbackAndPrivateIpsByDefault(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		new DamEnrichmentConfig(
			provider: DamEnrichmentConfig::PROVIDER_OLLAMA,
			endpoint: 'http://127.0.0.1:11434',
		);
	}

	public function testAllowsPrivateHttpEndpointWhenEnvFlagEnabled(): void
	{
		$_ENV[DamEnrichmentConfig::ALLOW_PRIVATE_ENDPOINTS_ENV] = 'true';

		$config = new DamEnrichmentConfig(
			provider: DamEnrichmentConfig::PROVIDER_OLLAMA,
			endpoint: 'http://127.0.0.1:11434',
		);

		self::assertTrue($config->isEndpointAllowed());
		self::assertTrue($config->isConfigured());
	}

	public function testRejectsInvalidTesseractLanguagesAndRoleKey(): void
	{
		try {
			new DamEnrichmentConfig(tesseractLanguages: 'en-US; rm -rf /');
			self::fail('Expected invalid tesseractLanguages to throw.');
		} catch (\InvalidArgumentException) {
			self::addToAssertionCount(1);
		}

		$this->expectException(\InvalidArgumentException::class);
		new DamEnrichmentConfig(reviewerRoleKey: 'invalid-role!');
	}

	public function testRejectsIpv4MappedIpv6CgnatNat64AndLocalhostVariants(): void
	{
		$blocked = [
			'https://[::ffff:127.0.0.1]/v1',
			'https://[::ffff:169.254.169.254]/latest',
			'https://[64:ff9b::10.0.0.1]/v1',
			'https://100.64.0.1/v1',
			'https://localhost./v1',
			'https://api.localhost/v1',
		];

		foreach ($blocked as $url) {
			try {
				DamEnrichmentConfig::validateAndResolveEndpointUrl($url, 'endpoint', resolveDns: false);
				self::fail(sprintf('Expected SSRF rejection for %s', $url));
			} catch (\InvalidArgumentException) {
				self::addToAssertionCount(1);
			}
		}
	}

	public function testDebugInfoRedactsApiKey(): void
	{
		$config = new DamEnrichmentConfig(apiKey: 'sk-secret-123');
		$debug = $config->__debugInfo();

		self::assertSame('[REDACTED]', $debug['apiKey']);
	}
}
