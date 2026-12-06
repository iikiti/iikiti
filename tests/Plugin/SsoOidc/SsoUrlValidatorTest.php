<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SsoOidc;

use iikiti\Extension\SsoOidc\Service\SsoUrlValidator;
use PHPUnit\Framework\TestCase;

final class SsoUrlValidatorTest extends TestCase
{
	public function testBlocksMetadataAddress(): void
	{
		$validator = new SsoUrlValidator();
		$this->expectException(\InvalidArgumentException::class);
		(void) $validator->assertSafeUrl('https://169.254.169.254/latest/meta-data/');
	}

	public function testBlocksBracketedIpv6Loopback(): void
	{
		$validator = new SsoUrlValidator();
		$this->expectException(\InvalidArgumentException::class);
		(void) $validator->assertSafeUrl('https://[::1]/jwks.json');
	}

	public function testBlocksIpv4MappedIpv6Metadata(): void
	{
		$validator = new SsoUrlValidator();
		$this->expectException(\InvalidArgumentException::class);
		(void) $validator->assertSafeUrl('https://[::ffff:169.254.169.254]/latest/meta-data/');
	}

	public function testBlocksIpv4MappedIpv6HexLoopback(): void
	{
		$validator = new SsoUrlValidator();
		$this->expectException(\InvalidArgumentException::class);
		(void) $validator->assertSafeUrl('https://[::ffff:7f00:1]/jwks.json');
	}

	public function testBlocksUrlWithFragment(): void
	{
		$validator = new SsoUrlValidator();
		$this->expectException(\InvalidArgumentException::class);
		(void) $validator->assertSafeUrl('https://93.184.216.34/jwks.json#frag');
	}

	public function testFailsClosedOnUnresolvableHost(): void
	{
		$validator = new SsoUrlValidator();
		$this->expectException(\InvalidArgumentException::class);
		(void) $validator->assertSafeUrl('https://nonexistent.invalid/.well-known/openid-configuration');
	}

	public function testAllowsExplicitlyAllowlistedIntranetHostAndReturnsCanonicalUrl(): void
	{
		$_ENV['IIKITI_SSO_INTERNAL_HOSTS'] = 'keycloak.corp.internal';
		try {
			$validator = new SsoUrlValidator();
			$canonical = $validator->assertSafeUrl('https://keycloak.corp.internal/realms/main/.well-known/openid-configuration');
			self::assertSame('https://keycloak.corp.internal/realms/main/.well-known/openid-configuration', $canonical);
		} finally {
			unset($_ENV['IIKITI_SSO_INTERNAL_HOSTS']);
		}
	}
}
