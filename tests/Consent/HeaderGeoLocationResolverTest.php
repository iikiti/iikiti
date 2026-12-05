<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Consent;

use iikiti\Extension\ConsentManagement\Service\HeaderGeoLocationResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class HeaderGeoLocationResolverTest extends TestCase
{
	protected function tearDown(): void
	{
		unset($_ENV['CONSENT_TRUST_GEO_HEADERS'], $_ENV['CONSENT_DEFAULT_COUNTRY'], $_ENV['CONSENT_DEFAULT_REGION']);
	}

	public function testIgnoresUntrustedProxyHeadersAndFallsBackToEnv(): void
	{
		$_ENV['CONSENT_DEFAULT_COUNTRY'] = 'DE';
		$req = Request::create('/');
		$req->headers->set('X-Geo-Country', 'US');
		$req->headers->set('X-Geo-Region', 'CA');

		$resolver = new HeaderGeoLocationResolver();
		$geo = $resolver->resolve($req);

		self::assertSame('DE', $geo->country);
		self::assertSame('env', $geo->source);
	}

	public function testReadsHeadersWhenExplicitlyTrusted(): void
	{
		$_ENV['CONSENT_TRUST_GEO_HEADERS'] = '1';
		$req = Request::create('/');
		$req->headers->set('CF-IPCountry', 'us');
		$req->headers->set('CF-Region-Code', 'ca');

		$resolver = new HeaderGeoLocationResolver();
		$geo = $resolver->resolve($req);

		self::assertSame('US', $geo->country);
		self::assertSame('CA', $geo->region);
		self::assertSame('header', $geo->source);
	}
}
