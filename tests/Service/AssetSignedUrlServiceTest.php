<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Service\AssetSignedUrlService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class AssetSignedUrlServiceTest extends TestCase
{
	public function testGeneratesAndVerifiesSignedAssetUrlWithUriSignerAndState(): void
	{
		$service = new AssetSignedUrlService('dedicated-asset-signing-secret', 'fallback-app-secret');
		$token = str_repeat('a', 64);
		$asset = new UploadedDigitalAsset('Contract', 'application/pdf', $token);
		$asset->setChecksum('checksum-v1');
		$site = $this->createStub(Site::class);
		$site->method('getId')->willReturn(42);

		$now = 1764300000;
		$result = $service->generate($asset, $site, 'original', 600, 'attachment', 3, $now);
		$state = AssetSignedUrlService::stateToken($asset);

		self::assertStringStartsWith('/assets/signed/'.$token.'/original?', $result['url']);
		self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $result['signature']);
		self::assertSame((new \DateTimeImmutable('@'.($now + 600)))->format(\DateTimeInterface::ATOM), $result['expiresAt']);

		parse_str((string) parse_url($result['url'], PHP_URL_QUERY), $query);
		self::assertSame((string) ($now + 600), $query['_expiration'] ?? null);
		self::assertSame('42', $query['site'] ?? null);
		self::assertSame('attachment', $query['d'] ?? null);
		self::assertSame('3', $query['v'] ?? null);
		self::assertSame($result['signature'], $query['_hash'] ?? null);

		self::assertTrue($service->verify($token, 'original', 42, $now + 600, 'attachment', $result['signature'], 3, $now + 599, $state));
		self::assertFalse($service->verify($token, 'original', 42, $now + 600, 'attachment', $result['signature'], 3, $now + 601, $state));
		self::assertFalse($service->verify($token, 'thumbnail', 42, $now + 600, 'attachment', $result['signature'], 3, $now, $state));
		self::assertFalse($service->verify($token, 'original', 99, $now + 600, 'attachment', $result['signature'], 3, $now, $state));
		self::assertFalse($service->verify($token, 'original', 42, $now + 600, 'inline', $result['signature'], 3, $now, $state));
		self::assertFalse($service->verify($token, 'original', 42, $now + 600, 'attachment', $result['signature'], 4, $now, $state));

		$request = Request::create($result['url'], 'GET');
		self::assertTrue($service->verifyRequest($request, $asset, $site, 'original', $now + 10));

		// Replacing asset content changes checksum/version state and invalidates older signed URLs.
		$asset->setChecksum('checksum-v2');
		self::assertFalse($service->verifyRequest($request, $asset, $site, 'original', $now + 10));
	}

	public function testSupportsRotatingCommaSeparatedSecretsAndApplicationSecretFallback(): void
	{
		$oldSigner = new AssetSignedUrlService('old-secret', 'app-secret');
		$token = str_repeat('b', 64);
		$asset = new UploadedDigitalAsset('Photo', 'image/png', $token);
		$site = $this->createStub(Site::class);
		$site->method('getId')->willReturn(7);

		$now = 1764300000;
		$signedByOld = $oldSigner->generate($asset, $site, 'thumbnail', 900, 'inline', null, $now);
		$state = AssetSignedUrlService::stateToken($asset);

		$rotating = new AssetSignedUrlService('new-secret, old-secret', 'app-secret');
		self::assertTrue($rotating->verify($token, 'thumbnail', 7, $now + 900, 'inline', $signedByOld['signature'], null, $now, $state));

		$fallback = new AssetSignedUrlService('', 'app-secret-only');
		$signedFallback = $fallback->generate($asset, $site, 'thumbnail', 900, 'inline', null, $now);
		self::assertTrue($fallback->verify($token, 'thumbnail', 7, $now + 900, 'inline', $signedFallback['signature'], null, $now, $state));

		$differentSecret = new AssetSignedUrlService('', 'other-secret');
		self::assertFalse($differentSecret->verify($token, 'thumbnail', 7, $now + 900, 'inline', $signedFallback['signature'], null, $now, $state));
	}

	public function testRejectsOutOfBoundsTtl(): void
	{
		$service = new AssetSignedUrlService('secret');
		$asset = new UploadedDigitalAsset('Photo', 'image/png', str_repeat('c', 64));
		$site = $this->createStub(Site::class);
		$site->method('getId')->willReturn(1);

		$this->expectException(\InvalidArgumentException::class);
		$service->generate($asset, $site, 'original', 86401);
	}

	public function testRejectsInvalidDisposition(): void
	{
		$service = new AssetSignedUrlService('secret');
		$asset = new UploadedDigitalAsset('Photo', 'image/png', str_repeat('d', 64));
		$site = $this->createStub(Site::class);
		$site->method('getId')->willReturn(1);

		$this->expectException(\InvalidArgumentException::class);
		$service->generate($asset, $site, 'original', 300, 'popup');
	}
}
