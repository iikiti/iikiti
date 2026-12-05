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
		$validator->assertSafeUrl('https://169.254.169.254/latest/meta-data/');
	}

	public function testBlocksBracketedIpv6Loopback(): void
	{
		$validator = new SsoUrlValidator();
		$this->expectException(\InvalidArgumentException::class);
		$validator->assertSafeUrl('https://[::1]/jwks.json');
	}

	public function testBlocksIpv4MappedIpv6Metadata(): void
	{
		$validator = new SsoUrlValidator();
		$this->expectException(\InvalidArgumentException::class);
		$validator->assertSafeUrl('https://[::ffff:169.254.169.254]/latest/meta-data/');
	}

	public function testFailsClosedOnUnresolvableHost(): void
	{
		$validator = new SsoUrlValidator();
		$this->expectException(\InvalidArgumentException::class);
		$validator->assertSafeUrl('https://nonexistent.invalid/.well-known/openid-configuration');
	}

	public function testAllowsExplicitlyAllowlistedIntranetHost(): void
	{
		$_ENV['IIKITI_SSO_INTERNAL_HOSTS'] = 'keycloak.corp.internal';
		try {
			$validator = new SsoUrlValidator();
			$validator->assertSafeUrl('https://keycloak.corp.internal/realms/main/.well-known/openid-configuration');
			$this->addToAssertionCount(1);
		} finally {
			unset($_ENV['IIKITI_SSO_INTERNAL_HOSTS']);
		}
	}
}
