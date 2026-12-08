<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\Release;

use iikiti\CMS\Content\Release\Preview\ReleasePreviewSigner;
use iikiti\CMS\Entity\Content\ContentReleasePreviewLink;
use PHPUnit\Framework\TestCase;

final class ReleasePreviewSignerTest extends TestCase
{
	public function testUrlAndCookieSigningAndVerification(): void
	{
		$signer = new ReleasePreviewSigner('test-preview-secret-1234567890', 'fallback-secret');
		$now = new \DateTimeImmutable('2026-12-08T12:00:00Z');
		$expiresAt = $now->modify('+1 hour');
		$tokenId = bin2hex(random_bytes(16));
		$salt = bin2hex(random_bytes(16));

		$link = new ContentReleasePreviewLink($tokenId, 42, 7, $expiresAt, $salt, 'Launch Preview', '/landing', 1, 10);

		$urlParams = $signer->signUrlParams($link);
		self::assertTrue($signer->verifyUrlParams($link, $urlParams['_expiration'], $urlParams['_hash'], $now->getTimestamp()));
		self::assertFalse($signer->verifyUrlParams($link, $urlParams['_expiration'], 'tampered', $now->getTimestamp()));
		self::assertFalse($signer->verifyUrlParams($link, $urlParams['_expiration'], $urlParams['_hash'], $expiresAt->getTimestamp() + 1));

		$cookieVal = $signer->buildCookieValue($link, $expiresAt->getTimestamp());
		$parsed = $signer->parseCookieValue($cookieVal);
		self::assertNotNull($parsed);
		self::assertSame($tokenId, $parsed['tokenId']);
		self::assertTrue($signer->verifyCookieSignature($link, $parsed['exp'], $parsed['sig'], $now->getTimestamp()));
		self::assertFalse($signer->verifyCookieSignature($link, $parsed['exp'], str_repeat('0', 64), $now->getTimestamp()));

		$exitToken = $signer->buildExitToken($cookieVal);
		self::assertTrue($signer->verifyExitToken($cookieVal, $exitToken));
		self::assertFalse($signer->verifyExitToken($cookieVal, 'wrong-token'));
	}

	public function testSanitizeRelativePathPreventsOpenRedirects(): void
	{
		$signer = new ReleasePreviewSigner('secret', 'fallback');

		self::assertSame('/about?foo=1', $signer->sanitizeRelativePath('/about?foo=1'));
		self::assertSame('/', $signer->sanitizeRelativePath('https://evil.example/phish'));
		self::assertSame('/', $signer->sanitizeRelativePath('//evil.example/phish'));
		self::assertSame('/', $signer->sanitizeRelativePath("/bad\r\nheader"));
		self::assertSame('/', $signer->sanitizeRelativePath('/\\evil'));
	}
}
