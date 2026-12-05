<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\MfaWebauthn;

use iikiti\Extension\MfaWebauthn\Service\WebauthnRelyingPartyResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class WebauthnRelyingPartyResolverTest extends TestCase
{
	public function testValidatesRpIdSuffixRules(): void
	{
		$resolver = new WebauthnRelyingPartyResolver();
		self::assertTrue($resolver->isValidRpIdForHost('example.com', 'example.com'));
		self::assertTrue($resolver->isValidRpIdForHost('example.com', 'intranet.example.com'));
		self::assertFalse($resolver->isValidRpIdForHost('example.com', 'evil-example.com'));
		self::assertFalse($resolver->isValidRpIdForHost('other.com', 'intranet.example.com'));
	}

	public function testResolvesOriginFromRequest(): void
	{
		$resolver = new WebauthnRelyingPartyResolver();
		$request = Request::create('https://intranet.example.com/login');
		self::assertSame('intranet.example.com', $resolver->resolveRpId($request));
		self::assertSame(['https://intranet.example.com'], $resolver->resolveAllowedOrigins($request));
	}
}
